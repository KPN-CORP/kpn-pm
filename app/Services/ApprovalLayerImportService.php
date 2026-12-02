<?php

namespace App\Services;

use App\Models\ApprovalLayer;
use App\Models\ApprovalLayerBackup;
use App\Models\Employee;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Import Layer Setting (Goals) dari Excel secara aman.
 *
 * Versi lama menghapus layer semua employee_id di kolom pertama file dulu,
 * baru meng-insert baris satu per satu tanpa transaksi. Kalau satu baris
 * gagal, karyawan sisanya kehilangan layer tanpa pengganti. Kalau kolom ID
 * berformat angka, 01117040008 terbaca 1117040008: delete tetap kena
 * (MySQL membandingkan string vs angka secara numerik) tetapi insert
 * tersimpan dengan ID tanpa nol di depan.
 *
 * Sekarang: seluruh file divalidasi dulu (tidak ada perubahan bila ada satu
 * error pun), lalu backup + delete + insert dijalankan dalam satu transaksi.
 */
class ApprovalLayerImportService
{
    public const MAX_LAYER = 6;

    private const REQUIRED_COLUMNS = ['employee_id', 'approver_id', 'layer'];

    /**
     * Validasi isi sheet pertama.
     *
     * @param  array<int, array<int, mixed>>  $sheet  baris mentah, baris 0 = header
     * @return array{layers: array<string, array<int, string>>, errors: array<int, string>, fixed_ids: int}
     *               layers = employee_id => [layer => approver_id]
     */
    public function parse(array $sheet): array
    {
        $errors = [];

        $header = array_map(fn ($h) => Str::slug((string) $h, '_'), $sheet[0] ?? []);
        $columns = [];
        $missing = [];
        foreach (self::REQUIRED_COLUMNS as $name) {
            $index = array_search($name, $header, true);
            if ($index === false) {
                $missing[] = $name;
            }
            $columns[$name] = $index;
        }

        if ($missing) {
            $errors[] = 'Kolom '.implode(', ', $missing).' tidak ditemukan di header (baris 1). Header wajib: '
                .implode(', ', self::REQUIRED_COLUMNS).'. Header yang terbaca: '.(implode(', ', array_filter($header)) ?: '(kosong)');

            return ['layers' => [], 'errors' => $errors, 'fixed_ids' => 0];
        }

        $rows = [];
        for ($i = 1; $i < count($sheet); $i++) {
            $line = $i + 1; // nomor baris seperti di Excel
            $employeeId = $this->cellId($sheet[$i][$columns['employee_id']] ?? null);
            $approverId = $this->cellId($sheet[$i][$columns['approver_id']] ?? null);
            $layerRaw = trim((string) ($sheet[$i][$columns['layer']] ?? ''));

            if ($employeeId === '' && $approverId === '' && $layerRaw === '') {
                continue; // baris kosong
            }

            if ($employeeId === '') {
                $errors[] = "Baris {$line}: employee_id kosong.";
            }
            if ($approverId === '') {
                $errors[] = "Baris {$line}: approver_id kosong.";
            }
            if (! preg_match('/^\d+$/', $layerRaw) || (int) $layerRaw < 1 || (int) $layerRaw > self::MAX_LAYER) {
                $errors[] = "Baris {$line}: layer '{$layerRaw}' harus angka 1 sampai ".self::MAX_LAYER.'.';
            }

            $rows[] = ['line' => $line, 'employee_id' => $employeeId, 'approver_id' => $approverId, 'layer' => (int) $layerRaw];
        }

        if (! $rows && ! $errors) {
            $errors[] = 'File tidak berisi data layer.';
        }

        // Cocokkan ID dengan tabel employees. ID yang kehilangan nol di depan
        // (sel Excel berformat angka) dikembalikan ke ID aslinya bila cocok
        // dengan tepat satu karyawan.
        $ids = collect($rows)->flatMap(fn ($r) => [$r['employee_id'], $r['approver_id']])->filter()->unique()->values();
        $resolved = $this->resolveIds($ids->all());
        $fixed = 0;

        foreach ($rows as &$row) {
            foreach (['employee_id', 'approver_id'] as $field) {
                if ($row[$field] === '') {
                    continue;
                }
                $match = $resolved[$row[$field]] ?? null;
                if ($match === null) {
                    $errors[] = "Baris {$row['line']}: {$field} '{$row[$field]}' tidak ditemukan di data karyawan.";
                } elseif ($match['deleted'] && $field === 'approver_id') {
                    $errors[] = "Baris {$row['line']}: approver '{$match['id']}' sudah tidak aktif (resign).";
                } else {
                    if ($match['id'] !== $row[$field]) {
                        $fixed++;
                    }
                    $row[$field] = $match['id'];
                }
            }
            if ($row['employee_id'] !== '' && $row['employee_id'] === $row['approver_id']) {
                $errors[] = "Baris {$row['line']}: karyawan tidak boleh menjadi approver untuk dirinya sendiri.";
            }
        }
        unset($row);

        // Per karyawan: layer tidak boleh dobel, harus berurutan dari 1, dan
        // approver yang sama tidak boleh muncul di dua layer.
        $layers = [];
        foreach (collect($rows)->groupBy('employee_id') as $employeeId => $group) {
            if ($employeeId === '') {
                continue;
            }
            $byLayer = [];
            foreach ($group as $row) {
                if (isset($byLayer[$row['layer']])) {
                    $errors[] = "Karyawan {$employeeId}: layer {$row['layer']} muncul lebih dari sekali (baris {$row['line']}).";
                }
                $byLayer[$row['layer']] = $row['approver_id'];
            }
            ksort($byLayer);
            if (array_keys($byLayer) !== range(1, count($byLayer))) {
                $errors[] = "Karyawan {$employeeId}: layer harus berurutan mulai dari 1 (yang ada: ".implode(', ', array_keys($byLayer)).').';
            }
            if (count(array_unique($byLayer)) !== count($byLayer)) {
                $errors[] = "Karyawan {$employeeId}: approver yang sama dipakai di lebih dari satu layer.";
            }
            $layers[$employeeId] = $byLayer;
        }

        return ['layers' => $errors ? [] : $layers, 'errors' => array_values(array_unique($errors)), 'fixed_ids' => $fixed];
    }

    /**
     * Ganti layer karyawan di $layers: backup layer lama, hapus, insert baru,
     * semuanya dalam satu transaksi.
     *
     * @param  array<string, array<int, string>>  $layers
     * @return array{employees: int, backed_up: int, inserted: int}
     */
    public function apply(array $layers, $userId): array
    {
        $employeeIds = array_map('strval', array_keys($layers));

        return DB::transaction(function () use ($layers, $employeeIds, $userId) {
            $old = ApprovalLayer::whereIn('employee_id', $employeeIds)->lockForUpdate()->get();

            foreach ($old->chunk(500) as $chunk) {
                ApprovalLayerBackup::insert($chunk->map(fn ($layer) => [
                    'employee_id' => $layer->employee_id,
                    'approver_id' => $layer->approver_id,
                    'layer' => $layer->layer,
                    'updated_by' => $layer->updated_by,
                    'created_at' => $layer->created_at,
                    'updated_at' => $layer->updated_at,
                ])->all());
            }

            ApprovalLayer::whereIn('employee_id', $employeeIds)->delete();

            $now = now();
            $insert = [];
            foreach ($layers as $employeeId => $byLayer) {
                foreach ($byLayer as $layer => $approverId) {
                    $insert[] = [
                        'employee_id' => (string) $employeeId,
                        'approver_id' => $approverId,
                        'layer' => (string) $layer,
                        'updated_by' => $userId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
            foreach (array_chunk($insert, 500) as $chunk) {
                ApprovalLayer::insert($chunk);
            }

            return ['employees' => count($layers), 'backed_up' => $old->count(), 'inserted' => count($insert)];
        });
    }

    /** Nilai sel ID sebagai string, tanpa ".0" dari sel angka. */
    private function cellId($value): string
    {
        if (is_float($value) && floor($value) == $value) {
            return number_format($value, 0, '', '');
        }

        return trim((string) $value);
    }

    /**
     * @param  array<int, string>  $ids
     * @return array<string, array{id: string, deleted: bool}>
     */
    private function resolveIds(array $ids): array
    {
        if (! $ids) {
            return [];
        }

        $exact = Employee::whereIn('employee_id', $ids)->get(['employee_id', 'deleted_at'])
            ->mapWithKeys(fn ($e) => [(string) $e->employee_id => ['id' => (string) $e->employee_id, 'deleted' => $e->deleted_at !== null]])
            ->all();

        $resolved = [];
        $padCandidates = [];
        foreach ($ids as $id) {
            if (isset($exact[$id])) {
                $resolved[$id] = $exact[$id];
            } elseif (ctype_digit($id)) {
                $padCandidates[$id] = true;
            }
        }

        // ID tanpa nol di depan: cari employee_id yang sama setelah nol di depannya dibuang.
        if ($padCandidates) {
            $matches = Employee::whereIn(DB::raw("TRIM(LEADING '0' FROM employee_id)"), array_map(fn ($id) => ltrim($id, '0'), array_keys($padCandidates)))
                ->get(['employee_id', 'deleted_at'])
                ->groupBy(fn ($e) => ltrim((string) $e->employee_id, '0'));

            foreach (array_keys($padCandidates) as $id) {
                $found = $matches[ltrim($id, '0')] ?? collect();
                $active = $found->whereNull('deleted_at');
                $pick = $active->count() === 1 ? $active->first() : ($found->count() === 1 ? $found->first() : null);
                if ($pick) {
                    $resolved[$id] = ['id' => (string) $pick->employee_id, 'deleted' => $pick->deleted_at !== null];
                }
            }
        }

        return $resolved;
    }
}
