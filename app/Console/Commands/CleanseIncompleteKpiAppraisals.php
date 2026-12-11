<?php

namespace App\Console\Commands;

use App\Models\Appraisal;
use App\Models\AppraisalContributor;
use App\Models\ApprovalRequest;
use App\Models\ApprovalSnapshots;
use App\Models\Calibration;
use App\Models\Goal;
use App\Services\AppService;
use App\Services\KPIService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Hapus (soft delete) appraisal yang sudah dibuat/disubmit padahal goal-nya masih punya KPI dengan
 * Review Period / Calc Method kosong. Setelah ini admin bisa import goals untuk melengkapi kedua field
 * (import menolak karyawan yang sudah punya appraisal), karyawan update achievement, lalu initiate ulang.
 *
 * Yang dihapus, sama seperti Revoke di Appraisal Task: appraisal, approval request (Appraisal),
 * baris contributor manager dan calibration. Review 360 (peers/subordinate) TIDAK dihapus: appraisal_id-nya
 * dipindah ke UUID yatim supaya AppraisalContributor::relinkOrphans menautkannya ke appraisal baru.
 *
 * Default hanya laporan (dry run). Tulis ke database dengan --force.
 *
 *   php artisan appraisal:cleanse-incomplete-kpi
 *   php artisan appraisal:cleanse-incomplete-kpi --employee=01113110010 --force
 */
class CleanseIncompleteKpiAppraisals extends Command
{
    protected $signature = 'appraisal:cleanse-incomplete-kpi
                            {--period= : Appraisal period (default: active appraisal period)}
                            {--employee=* : Only these employee_id(s)}
                            {--include-approved : Also cleanse appraisals whose manager approval is already Approved}
                            {--force : Actually write. Without it the command only reports}';

    protected $description = 'Soft-delete appraisals submitted while their goal KPIs have no Review Period / Calc Method';

    private const REVIEW_360 = ['peers', 'subordinate'];

    public function handle(AppService $appService): int
    {
        $period = $this->option('period') ?: $appService->appraisalPeriod();
        $employees = array_filter((array) $this->option('employee'));
        $force = (bool) $this->option('force');
        $includeApproved = (bool) $this->option('include-approved');

        $appraisals = Appraisal::where('period', $period)
            ->when($employees, fn ($q) => $q->whereIn('employee_id', $employees))
            ->orderBy('employee_id')
            ->get();

        $goals = Goal::where('period', $period)
            ->whereIn('employee_id', $appraisals->pluck('employee_id')->unique())
            ->get()
            ->keyBy('employee_id');

        $requests = ApprovalRequest::where('period', $period)
            ->where('category', 'Appraisal')
            ->whereIn('form_id', $appraisals->pluck('id'))
            ->get()
            ->keyBy('form_id');

        $rows = [];
        $done = $skipped = 0;

        foreach ($appraisals as $appraisal) {
            $goal = $goals->get($appraisal->employee_id);
            $message = $goal ? KPIService::incompleteKpiMessage($goal) : null;
            if (! $message) {
                continue;
            }

            $request = $requests->get($appraisal->id);
            $missing = Str::between($message, 'not set for ', '. Please');

            if (! $includeApproved && $request && $request->status === 'Approved') {
                $rows[] = [$appraisal->employee_id, $appraisal->form_status, $request->status, $missing, '-', 'SKIPPED (approved)'];
                $skipped++;

                continue;
            }

            $counts = $this->cleanse($appraisal, $request, $period, $missing, $force);
            $rows[] = [
                $appraisal->employee_id,
                $appraisal->form_status,
                $request->status ?? '-',
                $missing,
                "mgr:{$counts['manager']} 360:{$counts['review360']} cal:{$counts['calibration']}",
                $force ? 'CLEANSED' : 'would cleanse',
            ];
            $done++;
        }

        $this->info(($force ? '' : '[DRY RUN] ')."Appraisal period $period: {$appraisals->count()} appraisals checked.");

        if ($rows) {
            $this->table(['Employee', 'Form status', 'Approval', 'Incomplete KPI', 'Related rows', 'Result'], $rows);
        }

        $this->info(($force ? 'Cleansed' : 'Would cleanse').": $done, skipped (approved): $skipped.");

        if (! $force && $done) {
            $this->warn('Nothing was written. Re-run with --force to apply.');
        }

        return self::SUCCESS;
    }

    /**
     * @return array{manager:int, review360:int, calibration:int}
     */
    private function cleanse(Appraisal $appraisal, ?ApprovalRequest $request, $period, string $missing, bool $force): array
    {
        $contributors = AppraisalContributor::where('appraisal_id', $appraisal->id)->get();
        [$review360, $others] = $contributors->partition(fn ($c) => in_array($c->contributor_type, self::REVIEW_360, true));
        $calibrations = Calibration::where('appraisal_id', $appraisal->id)->get();

        $counts = [
            'manager' => $others->count(),
            'review360' => $review360->count(),
            'calibration' => $calibrations->count(),
        ];

        if (! $force) {
            return $counts;
        }

        DB::transaction(function () use ($appraisal, $request, $period, $missing, $review360, $others, $calibrations) {
            // Review 360 dijadikan yatim (appraisal_id tidak ada di tabel appraisals) supaya
            // relinkOrphans menautkannya ke appraisal baru saat karyawan initiate ulang.
            if ($review360->isNotEmpty()) {
                $orphanId = (string) Str::uuid();
                foreach ($review360 as $row) {
                    ApprovalSnapshots::where('form_id', $appraisal->id)
                        ->where('employee_id', $appraisal->employee_id)
                        ->where('created_by', $row->created_by)
                        ->update(['form_id' => $orphanId]);
                    $row->appraisal_id = $orphanId;
                    $row->save();
                }
            }

            $others->each->delete();
            $calibrations->each->delete();

            if ($request) {
                DB::table('approval_logs')->insert([
                    'approval_request_id' => $request->id,
                    'actor_employee_id' => 'system',
                    'action' => 'CLEANSE',
                    'comments' => "Appraisal removed: Review Period / Calc Method not set for $missing",
                    'acted_at' => now(),
                    'module' => 'approval_request',
                    'loggable_id' => (string) $appraisal->id,
                    'loggable_type' => ApprovalRequest::class,
                    'status_from' => (string) ($request->status ?? 'Unknown'),
                    'status_to' => 'Revoked',
                    'approver_from' => (string) ($request->current_approval_id ?? ''),
                    'approver_to' => (string) ($request->current_approval_id ?? ''),
                    'meta_json' => json_encode(['period' => $period, 'employee_id' => $appraisal->employee_id, 'category' => 'Appraisal', 'command' => $this->getName()]),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $request->delete();
            }

            $appraisal->delete();
        });

        Log::channel('audit')->info('AUDIT', [
            'action' => 'CLEANSE_INCOMPLETE_KPI_APPRAISAL',
            'appraisal_id' => $appraisal->id,
            'employee_id' => $appraisal->employee_id,
            'period' => $period,
            'incomplete' => $missing,
            'counts' => $counts,
        ]);

        return $counts;
    }
}
