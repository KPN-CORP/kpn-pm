<?php

namespace App\Console\Commands;

use App\Services\KPIService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Ubah calculation_method di goals.form_data dari label Excel ("Max", "Last Value", "Sum/Total")
 * ke value resources/goal.json ("max", "last", "sum"). Import Goals dulu menyimpan teks Excel
 * apa adanya, sehingga Update Achievement menampilkan Calc Method "-", achievement dihitung 0,
 * dan dropdown approval goal tidak memilih apa pun.
 *
 * Hanya nilai calculation_method yang diganti (string JSON lainnya tidak disentuh), updated_at tetap.
 * Nilai yang tidak dikenal dibiarkan dan dilaporkan.
 *
 * Default hanya laporan (dry run). Tulis ke database dengan --force.
 *
 *   php artisan goals:normalize-calc-method
 *   php artisan goals:normalize-calc-method --period=2026 --force
 */
class NormalizeGoalCalcMethod extends Command
{
    protected $signature = 'goals:normalize-calc-method
                            {--period= : Hanya goal periode ini}
                            {--employee= : Hanya goal employee_id ini}
                            {--force : Tulis perubahan ke database}';

    protected $description = 'Normalisasi calculation_method goal dari label (Max) ke value (max)';

    private const VALID = ['average', 'sum', 'last', 'max', 'min'];

    public function handle(): int
    {
        $force = (bool) $this->option('force');

        $query = DB::table('goals')
            ->select('id', 'employee_id', 'period', 'form_data')
            ->where('form_data', 'like', '%calculation_method%')
            ->orderBy('id');

        if ($this->option('period')) {
            $query->where('period', $this->option('period'));
        }
        if ($this->option('employee')) {
            $query->where('employee_id', $this->option('employee'));
        }

        $changedGoals = 0;
        $changes = [];   // "Max -> max" => jumlah KPI
        $unknown = [];   // nilai tidak dikenal => jumlah KPI

        foreach ($query->cursor() as $goal) {
            $goalChanged = false;

            $newJson = preg_replace_callback(
                '/("calculation_method"\s*:\s*)"((?:[^"\\\\]|\\\\.)*)"/',
                function ($m) use (&$goalChanged, &$changes, &$unknown) {
                    $raw = json_decode('"' . $m[2] . '"');
                    if (! is_string($raw) || $raw === '') {
                        return $m[0];
                    }

                    $normalized = KPIService::normalizeCalcMethod($raw);

                    if (! in_array($normalized, self::VALID, true)) {
                        $unknown[$raw] = ($unknown[$raw] ?? 0) + 1;

                        return $m[0];
                    }
                    if ($normalized === $raw) {
                        return $m[0];
                    }

                    $goalChanged = true;
                    $key = "{$raw} -> {$normalized}";
                    $changes[$key] = ($changes[$key] ?? 0) + 1;

                    return $m[1] . json_encode($normalized);
                },
                $goal->form_data
            );

            if (! $goalChanged || $newJson === null) {
                continue;
            }

            if (json_decode($newJson, true) === null) {
                $this->error("Goal {$goal->id}: hasil JSON tidak valid, dilewati.");

                continue;
            }

            $changedGoals++;
            $this->line("  {$goal->employee_id} / {$goal->period} / {$goal->id}");

            if ($force) {
                DB::table('goals')->where('id', $goal->id)->update(['form_data' => $newJson]);
            }
        }

        $this->newLine();
        $this->info(($force ? 'Diupdate' : 'Akan diupdate (dry run)') . ": {$changedGoals} goal");
        foreach ($changes as $key => $count) {
            $this->line("  {$key}: {$count} KPI");
        }
        foreach ($unknown as $value => $count) {
            $this->warn("  Tidak dikenal, dibiarkan: \"{$value}\" ({$count} KPI)");
        }

        if ($force && $changedGoals) {
            Log::info('goals:normalize-calc-method', ['goals' => $changedGoals, 'changes' => $changes]);
        } elseif (! $force && $changedGoals) {
            $this->comment('Jalankan dengan --force untuk menyimpan.');
        }

        return self::SUCCESS;
    }
}
