<?php

namespace App\Exports;

use App\Services\AchievementReportService;
use App\Services\KPIService;
use App\Support\GoalOptions;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

class AchievementReportExport implements FromQuery, WithMapping, WithHeadings, WithChunkReading, WithEvents, WithStrictNullComparison
{
    protected $groupCompany, $location, $company, $period;
    protected $permissionLocations, $permissionCompanies, $permissionGroupCompanies;

    public function __construct(
        $groupCompany, $location, $company, $period,
        $permissionLocations = [], $permissionCompanies = [], $permissionGroupCompanies = []
    ) {
        $this->groupCompany             = $groupCompany;
        $this->location                 = $location;
        $this->company                  = $company;
        $this->period                   = $period;
        $this->permissionLocations      = $permissionLocations;
        $this->permissionCompanies      = $permissionCompanies;
        $this->permissionGroupCompanies = $permissionGroupCompanies;
    }

    public function query()
    {
        $report = app(AchievementReportService::class);

        // Semua karyawan, sama dengan yang tampil di layar report.
        return $report->withSources($report->query((int) ($this->period ?: date('Y')), [
            'group_company' => $this->groupCompany,
            'location' => $this->location,
            'company' => $this->company,
        ], [
            'group_company' => $this->permissionGroupCompanies,
            'contribution_level_code' => $this->permissionCompanies,
            'work_area_code' => $this->permissionLocations,
        ]))->orderBy('employees_pa.fullname')->orderBy('employees_pa.employee_id');
    }

    /** Dipanggil Laravel Excel per chunk, sebelum map(). */
    public function prepareRows($rows)
    {
        return app(AchievementReportService::class)->hydrate($rows);
    }

    public function map($item): array
    {
        $status = [
            $item->deleted_at ? __('Resigned') : __('Active'),
            AchievementReportService::statusLabel($item->status),
        ];
        $formData = json_decode($item->goalModel->form_data ?? '', true) ?? [];

        if (! $formData) {
            return [[1, $item->employee_id, $item->fullname, ...array_fill(0, 22, ''), ...$status, '', '', '']];
        }

        $rows = [];
        $filled = ! empty($item->achievements);

        foreach ($formData as $kpiIndex => $kpi) {
            $ach = $item->achievements[$kpi['kpi_id'] ?? '']['ach'] ?? array_fill(1, 12, null);
            // Bulan review period kosong yang sudah jatuh tempo dihitung 0
            $values = KPIService::monthlyValues($kpi, $ach, $item->goalModel->period);
            $actual = KPIService::aggregate($kpi['calculation_method'] ?? 'last', $values, $kpi['review_period'] ?? null);
            $achievement = KPIService::achievement($actual, (float) ($kpi['target'] ?? 0), $kpi['type'] ?? 'Higher Better');
            $pa = $item->pa['kpis'][$kpiIndex] ?? null;

            $rows[] = [
                $kpiIndex + 1,
                $item->employee_id,
                $item->fullname,
                $kpi['kpi']         ?? '',
                $kpi['description'] ?? '',
                $kpi['target']      ?? 0,
                $kpi['uom']         ?? '',
                $kpi['weightage']   ?? 0,
                $kpi['type']        ?? '',
                GoalOptions::reviewPeriodLabels()[$kpi['review_period'] ?? ''] ?? '-', // Label ini dibaca lagi di AfterSheet
                GoalOptions::calculationMethodLabels()[KPIService::normalizeCalcMethod($kpi['calculation_method'] ?? null) ?? ''] ?? '-',
                ...array_map(fn ($month) => $ach[$month] ?? '', range(1, 12)),
                // Belum mengisi: kosong, bukan 0
                $filled ? round($actual, 2) : '',
                $filled ? round($achievement, 2) : '',
                ...$status,
                $pa['actual'] ?? '',
                $pa['achievement'] ?? '',
                $item->pa['source'] ?? '',
            ];
        }

        return $rows;
    }

    public function headings(): array
    {
        return [
            ['No', 'Employee ID', 'Employee Name', 'KPI', 'KPI Descriptions', 'Annual Target', 'UoM', 'Weight (%)', 'Type', 'Review Period', 'Calculation Method', 'Achievement', '', '', '', '', '', '', '', '', '', '', '', 'Total Achievement', 'Achievement (%)', 'Employee Status', 'Achievement Status', 'Total Achievement (PA)', 'Achievement (%) (PA)', 'PA Source'],
            ['', '', '', '', '', '', '', '', '', '', '', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec', '', '', '', '', '', '', '']
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function ($event) {
                $sheet = $event->sheet->getDelegate();
                $lastRow = $sheet->getHighestRow();
                $lastColumn = $sheet->getHighestColumn(); 

                $range = 'A1:' . $lastColumn . $lastRow;
                $sheet->getStyle($range)->applyFromArray([
                    'borders' => ['allBorders' => ['borderStyle' => 'thin']],
                ]);

                $sheet->getStyle("L3:Y{$lastRow}")
                    ->getNumberFormat()
                    ->setFormatCode(NumberFormat::FORMAT_NUMBER_00);

                $sheet->getStyle("AB3:AC{$lastRow}")
                    ->getNumberFormat()
                    ->setFormatCode(NumberFormat::FORMAT_NUMBER_00);

                $sheet->getStyle("F3:F{$lastRow}")
                    ->getNumberFormat()
                    ->setFormatCode(NumberFormat::FORMAT_NUMBER_00);

                // Merge headers
                foreach (range('A', 'K') as $col) { $sheet->mergeCells($col.'1:'.$col.'2'); }
                $sheet->mergeCells('L1:W1');
                $sheet->mergeCells('X1:X2');
                foreach (['Y', 'Z', 'AA', 'AB', 'AC', 'AD'] as $col) { $sheet->mergeCells($col.'1:'.$col.'2'); }

                $sheet->getStyle('A1:AD2')->applyFromArray([
                    'font' => ['bold' => true],
                    'alignment' => ['horizontal' => 'center', 'vertical' => 'center'],
                ]);

                // âœ… LOGIKA BARU: Loop langsung ke baris Excel, tidak butuh Cache!
                // Putih sekaligus untuk semua, lalu abu-abu hanya untuk bulan yang
                // tidak dipakai (per sel terlalu lambat untuk belasan ribu baris).
                $sheet->getStyle("L3:W{$lastRow}")->getFill()->applyFromArray([
                    'fillType'   => 'solid',
                    'startColor' => ['rgb' => 'FFFFFF'],
                ]);

                for ($row = 3; $row <= $lastRow; $row++) {
                    // Ambil tulisan label (contoh: "Monthly", "Quarterly") dari kolom J
                    $reviewLabel = strtolower(trim($sheet->getCell("J{$row}")->getValue() ?? ''));

                    foreach (array_diff(range(1, 12), $this->getActiveMonthsFromLabel($reviewLabel)) as $month) {
                        $sheet->getStyle(Coordinate::stringFromColumnIndex($month + 11).$row)->getFill()->applyFromArray([
                            'fillType'   => 'solid',
                            'startColor' => ['rgb' => 'D9D9D9'],
                        ]);
                    }
                }

            }
        ];
    }

    // âœ… Helpes diganti membaca Label langsung
    private function getActiveMonthsFromLabel(string $label): array
    {
        return match ($label) {
            'monthly', '1'    => range(1, 12),
            'bi-monthly', '2' => [2, 4, 6, 8, 10, 12],
            'quarterly', '3'  => [3, 6, 9, 12],
            'semester', '6'   => [6, 12],
            default           => range(1, 12),
        };
    }

    public function chunkSize(): int
    {
        return 1000;
    }
}