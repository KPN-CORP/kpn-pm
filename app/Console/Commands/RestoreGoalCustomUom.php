<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * Pulihkan isian UoM "Other" (custom_uom) yang terhapus saat goal di-approve. Form approval dulu
 * tidak mengirim custom_uom, sehingga tersimpan null dan UoM kosong di report.
 *
 * Nilai diambil dari approval_snapshots goal yang sama (terbaru dulu). KPI dicocokkan lewat kpi_id,
 * lalu nama KPI. Yang tidak ditemukan / meragukan tidak diubah dan dilaporkan. updated_at tetap.
 *
 * Default hanya laporan (dry run). Tulis ke database dengan --force.
 *
 *   php artisan goals:restore-custom-uom --period=2026
 *   php artisan goals:restore-custom-uom --period=2026 --force
 */
class RestoreGoalCustomUom extends Command
{
    protected $signature = 'goals:restore-custom-uom
                            {--period= : Hanya goal periode ini}
                            {--employee= : Hanya goal employee_id ini}
                            {--force : Tulis perubahan ke database}';

    protected $description = 'Pulihkan isian UoM "Other" yang terhapus saat approval goal';

    private array $standardUoms = [];

    public function handle(): int
    {
        $force = (bool) $this->option('force');
        $options = json_decode(File::get(base_path('resources/goal.json')), true);
        $this->standardUoms = collect($options['UoM'])->flatten()->all();

        $goals = DB::table('goals')
            ->select('id', 'employee_id', 'period', 'form_data')
            ->whereNull('deleted_at')
            ->when($this->option('period'), fn ($q, $period) => $q->where('period', $period))
            ->when($this->option('employee'), fn ($q, $employee) => $q->where('employee_id', $employee))
            ->orderBy('employee_id')
            ->get();

        $restored = [];
        $missing = [];
        $goalCount = 0;

        foreach ($goals as $goal) {
            $formData = json_decode($goal->form_data, true);
            $lost = is_array($formData) ? array_filter($formData, fn ($kpi) => $this->isLost($kpi)) : [];

            if (! $lost) {
                continue;
            }

            $snapshots = DB::table('approval_snapshots')
                ->where('form_id', $goal->id)
                ->orderByDesc('updated_at')
                ->orderByDesc('created_at')
                ->pluck('form_data')
                ->map(fn ($json) => json_decode($json, true) ?: []);

            $changes = [];

            foreach ($lost as $index => $kpi) {
                $value = $this->findCustomUom($kpi, $index, $snapshots);
                $row = [$goal->employee_id, $goal->period, mb_strimwidth($kpi['kpi'] ?? '', 0, 60, '...')];

                if ($value === null) {
                    $missing[] = $row;

                    continue;
                }

                $formData[$index]['custom_uom'] = $value;
                $changes[] = [...$row, $value];
            }

            if (! $changes) {
                continue;
            }

            // Syarat form_data lama: goal yang sedang diubah user tidak ditimpa
            if ($force && ! DB::table('goals')->where('id', $goal->id)->where('form_data', $goal->form_data)
                ->update(['form_data' => json_encode($formData)])) {
                $this->error("Goal {$goal->id} ({$goal->employee_id}) berubah saat diproses, dilewati. Jalankan ulang.");

                continue;
            }

            $goalCount++;
            array_push($restored, ...$changes);

            if ($force) {
                Log::info('goals:restore-custom-uom', ['goal_id' => $goal->id, 'changes' => $changes]);
            }
        }

        $this->table(['Employee ID', 'Period', 'KPI', 'UoM'], $restored);

        if ($missing) {
            $this->warn('Tidak ditemukan di riwayat, perlu diisi manual:');
            $this->table(['Employee ID', 'Period', 'KPI'], $missing);
        }

        $this->info(($force ? 'Dipulihkan' : 'Akan dipulihkan (dry run)').': '.count($restored)." KPI di {$goalCount} goal. Isi manual: ".count($missing).' KPI.');

        if (! $force && $restored) {
            $this->comment('Jalankan dengan --force untuk menyimpan.');
        }

        return self::SUCCESS;
    }

    private function isLost($kpi): bool
    {
        return ($kpi['uom'] ?? '') === 'Other' && trim((string) ($kpi['custom_uom'] ?? '')) === '';
    }

    private function findCustomUom(array $kpi, int|string $index, $snapshots): ?string
    {
        $name = fn ($item) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $item['kpi'] ?? '')));

        foreach ($snapshots as $items) {
            $byId = empty($kpi['kpi_id']) ? [] : array_filter($items, fn ($item) => ($item['kpi_id'] ?? null) === $kpi['kpi_id']);
            $matches = $byId ?: array_filter($items, fn ($item) => $name($item) === $name($kpi));
            $matches = array_filter($matches, fn ($item) => ! empty($item['uom']) && ! $this->isLost($item));

            if (! $matches) {
                continue;
            }

            // Nama KPI kembar dengan satuan berbeda: pakai yang urutannya sama
            $values = array_map(fn ($item) => $this->customUomOf($item), $matches);

            return count(array_unique($values)) === 1 ? reset($values) : ($values[$index] ?? null);
        }

        return null;
    }

    /** Satuan bebas di snapshot; null kalau saat itu UoM-nya satuan standar. */
    private function customUomOf(array $item): ?string
    {
        if ($item['uom'] === 'Other') {
            return trim($item['custom_uom']);
        }

        // Data lama: satuan bebas tersimpan langsung di uom
        return in_array($item['uom'], $this->standardUoms, true) ? null : $item['uom'];
    }
}
