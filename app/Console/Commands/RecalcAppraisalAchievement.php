<?php

namespace App\Console\Commands;

use App\Services\AppService;
use App\Services\KPIService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Hitung ulang 'achievement' KPI yang tersimpan di form appraisal (appraisals & appraisal_contributors)
 * dengan aturan KPIService::monthlyValues: bulan review period yang kosong dan sudah jatuh tempo
 * dihitung 0. Sebelumnya bulan kosong dilewati, sehingga Min/Last/Average bisa lebih tinggi.
 *
 * Hanya KPI yang punya tracking bulanan ('ach') yang dihitung ulang; field lain tidak diubah,
 * updated_at tetap. Kolom rating (appraisal_contributors / calibrations) TIDAK dihitung ulang,
 * hanya dilaporkan di CSV.
 *
 * Default hanya laporan (dry run) + CSV di storage/app/recalc-achievement/. Tulis ke database
 * dengan --force (form_data lama dibackup ke JSON di folder yang sama).
 *
 *   php artisan appraisals:recalc-achievement --period=2026
 *   php artisan appraisals:recalc-achievement --period=2026 --force
 */
class RecalcAppraisalAchievement extends Command
{
    protected $signature = 'appraisals:recalc-achievement
                            {--period= : Hanya appraisal periode ini}
                            {--employee= : Hanya appraisal employee_id ini}
                            {--force : Tulis perubahan ke database}';

    protected $description = 'Hitung ulang achievement KPI appraisal (bulan kosong yang sudah jatuh tempo = 0)';

    private array $goals = [];

    public function handle(AppService $appService): int
    {
        $force = (bool) $this->option('force');
        $stamp = now()->format('Ymd_His');
        $dir = 'recalc-achievement';
        $csvRows = [];
        $backup = [];
        $changed = ['appraisals' => 0, 'appraisal_contributors' => 0];
        $employees = [];

        $calibrations = DB::table('calibrations')
            ->whereNull('deleted_at')
            ->whereNotNull('rating')
            ->select('appraisal_id', 'rating')
            ->get()
            ->groupBy('appraisal_id')
            ->map(fn ($rows) => $rows->pluck('rating')->unique()->implode(' | '));

        $sources = [
            'appraisals' => DB::table('appraisals as a')
                ->leftJoin('employees as e', 'e.employee_id', '=', 'a.employee_id')
                ->whereNull('a.deleted_at')
                ->select('a.id', 'a.id as appraisal_id', 'a.goals_id', 'a.employee_id', 'e.fullname', 'a.period',
                    'a.form_status as status', 'a.form_data', 'a.rating',
                    DB::raw("'self' as contributor_type"), 'a.employee_id as contributor_id'),
            'appraisal_contributors' => DB::table('appraisal_contributors as c')
                ->join('appraisals as a', 'a.id', '=', 'c.appraisal_id')
                ->leftJoin('employees as e', 'e.employee_id', '=', 'c.employee_id')
                ->whereNull('c.deleted_at')
                ->select('c.id', 'c.appraisal_id', 'a.goals_id', 'c.employee_id', 'e.fullname', 'c.period',
                    'c.status', 'c.form_data', 'c.rating', 'c.contributor_type', 'c.contributor_id'),
        ];

        foreach ($sources as $table => $query) {
            $alias = $table === 'appraisals' ? 'a' : 'c';
            $query->where("{$alias}.form_data", 'like', '%"ach"%')->orderBy("{$alias}.id");
            if ($this->option('period')) {
                $query->where("{$alias}.period", $this->option('period'));
            }
            if ($this->option('employee')) {
                $query->where("{$alias}.employee_id", $this->option('employee'));
            }

            foreach ($query->cursor() as $row) {
                $goal = $this->goal($row->goals_id);
                $data = json_decode($row->form_data, true);

                if (! $goal || ! is_array($data['formData'] ?? null)) {
                    continue;
                }

                $rowChanged = false;
                $kpiRows = [];

                foreach ($data['formData'] as $f => $form) {
                    if (($form['formName'] ?? null) !== 'KPI') {
                        continue;
                    }

                    foreach ($form as $index => $entry) {
                        $kpi = is_numeric($index) ? ($goal['kpis'][$index] ?? null) : null;
                        if (! $kpi || ! is_array($entry['ach'] ?? null) || ! KPIService::canTrackAchievement($kpi)) {
                            continue;
                        }

                        $months = [];
                        foreach ($entry['ach'] as $m => $v) {
                            $months[(int) $m] = $v;
                        }

                        $old = $entry['achievement'] ?? null;
                        $new = KPIService::trackingActual($kpi, $months, $goal['period']);

                        if (is_numeric($old) && abs((float) $old - $new) < 0.000001) {
                            continue;
                        }

                        $rowChanged = true;
                        $data['formData'][$f][$index]['achievement'] = (string) $new;

                        $target = $kpi['target'] ?? 0;
                        $type = $kpi['type'] ?? 'Higher Better';
                        $oldPct = $appService->evaluate($old ?? 0, $target, $type);
                        $newPct = $appService->evaluate($new, $target, $type);
                        $weight = (float) ($kpi['weightage'] ?? 0);
                        $oldConv = $appService->conversion($oldPct);
                        $newConv = $appService->conversion($newPct);

                        $kpiRows[] = [
                            $table, $row->contributor_type, $row->contributor_id, $row->employee_id, $row->fullname,
                            $row->period, $row->appraisal_id, $row->status, $index + 1, $kpi['kpi'] ?? '',
                            $kpi['calculation_method'] ?? '', $kpi['review_period'] ?? '', $type, $target, $weight,
                            collect($months)->filter(fn ($v) => $v !== null && $v !== '')->map(fn ($v, $m) => "{$m}={$v}")->implode('; '),
                            $old, $new, round($oldPct, 2), round($newPct, 2), $oldConv, $newConv,
                            round(($newConv - $oldConv) * $weight / 100, 2),
                            $row->rating, $calibrations[$row->appraisal_id] ?? '',
                        ];
                    }
                }

                if (! $rowChanged) {
                    continue;
                }

                $changed[$table]++;
                $employees[$row->employee_id] = $row->fullname;
                array_push($csvRows, ...$kpiRows);

                if ($force) {
                    $backup[] = ['table' => $table, 'id' => $row->id, 'form_data' => $row->form_data];
                    DB::table($table)->where('id', $row->id)->update([
                        'form_data' => json_encode($data),
                        'updated_at' => DB::raw('updated_at'),
                    ]);
                }
            }
        }

        $header = ['source', 'contributor_type', 'contributor_id', 'employee_id', 'fullname', 'period', 'appraisal_id',
            'status', 'kpi_no', 'kpi', 'calc_method', 'review_period', 'type', 'target', 'weight', 'filled_months',
            'old_achievement', 'new_achievement', 'old_pct', 'new_pct', 'old_conversion', 'new_conversion',
            'kpi_score_delta', 'stored_rating', 'calibration_rating'];

        $csvPath = "{$dir}/impact_{$stamp}".($force ? '_applied' : '_dryrun').'.csv';
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $header);
        foreach ($csvRows as $line) {
            fputcsv($handle, $line);
        }
        rewind($handle);
        Storage::disk('local')->put($csvPath, stream_get_contents($handle));
        fclose($handle);

        if ($force && $backup) {
            Storage::disk('local')->put("{$dir}/backup_{$stamp}.json", json_encode($backup));
            Log::info('appraisals:recalc-achievement', ['changed' => $changed, 'backup' => "{$dir}/backup_{$stamp}.json"]);
        }

        $this->info(($force ? 'Diupdate' : 'Akan diupdate (dry run)').": {$changed['appraisals']} appraisal, "
            ."{$changed['appraisal_contributors']} form contributor, ".count($employees).' employee, '.count($csvRows).' KPI');
        $this->line('CSV: '.Storage::disk('local')->path($csvPath));
        if (! $force && $csvRows) {
            $this->comment('Jalankan dengan --force untuk menyimpan.');
        }

        return self::SUCCESS;
    }

    private function goal(?string $goalId): ?array
    {
        if (! $goalId) {
            return null;
        }

        if (! array_key_exists($goalId, $this->goals)) {
            $goal = DB::table('goals')->where('id', $goalId)->first(['period', 'form_data']);
            $this->goals[$goalId] = $goal ? [
                'period' => $goal->period,
                'kpis' => json_decode($goal->form_data, true) ?? [],
            ] : null;
        }

        return $this->goals[$goalId];
    }
}
