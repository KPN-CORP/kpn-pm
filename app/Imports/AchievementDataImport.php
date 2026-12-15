<?php

namespace App\Imports;

use App\Models\AchievementImportTransaction;
use App\Models\ApprovalLayer;
use App\Models\Goal;
use App\Models\KPIAchievement;
use App\Services\KPIAchievementSnapshotService;
use App\Services\KPIService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithStartRow;

class AchievementDataImport implements ToCollection, WithHeadingRow, WithStartRow
{
    public function headingRow(): int
    {
        return 2;
    }

    public function startRow(): int
    {
        return 3;
    }

    protected string $filePath;
    protected string $type;
    protected string $period;
    protected array $rows = [];
    protected array $transactions = [];

    protected KPIService $kpiService;

    protected array $allowedEmployeeIds = [];

    /** KPI goal yang sudah terisi baris Excel sebelumnya: goal_id => [index KPI => true] */
    protected array $matchedKpis = [];

    public function __construct(string $filePath, string $period, ?string $type = null)
    {
        $this->filePath = str_replace('public/', '', $filePath);
        $this->type = $type ?: 'admin';
        $this->period = $period;
        $this->kpiService = app(KPIService::class);

        $currentUser = Auth::user()->employee_id;

        if ($this->type === 'self') {

            $this->allowedEmployeeIds = [
                $currentUser
            ];

        } elseif ($this->type === 'team') {

            $this->allowedEmployeeIds =
                ApprovalLayer::query()
                ->where(
                    'approver_id',
                    $currentUser
                )
                ->where(
                    'layer',
                    1
                )
                ->pluck('employee_id')
                ->toArray();
        }
    }

    /**
     * Read excel rows
     */
    public function collection(Collection $collection)
{
    foreach ($collection as $index => $row) {
        $employeeId = trim($row['employee_id'] ?? '');
        $kpiName    = trim($row['kpi'] ?? '');

        if ($this->type !== 'admin') {
            if (!in_array($employeeId, $this->allowedEmployeeIds)) {
                $this->transactions[] = [
                    'status'      => 'ERROR',
                    'employee_id' => $employeeId,
                    'kpi'         => $kpiName,
                    'message'     => "Employee ID {$employeeId} not allowed for {$this->type} import",
                ];
                continue;
            }
        }

        if (empty($employeeId) || empty($kpiName)) {
            continue;
        }

        $goal = Goal::where('employee_id', $employeeId)
            ->where('period', $this->period)
            ->first();

        if (!$goal) {
            continue;
        }

        $formData = is_array($goal->form_data)
            ? $goal->form_data
            : json_decode($goal->form_data, true);

        if (!$formData) {
            continue;
        }

        // Ambil nilai dari Excel untuk matching
        $excelKpi        = Str::of($kpiName)->replaceMatches('/\s+/', ' ')->trim()->lower()->value();
        $excelPeriod     = $this->mapReviewPeriod(trim(strtolower($row['review_period'] ?? '')));
        $excelCalcMethod = $this->normalizeCalcMethod(trim(strtolower($row['calculation_method'] ?? '')));
        $excelWeightage  = $this->normalizeWeightage($row['weightage'] ?? null);
        $excelType       = trim(strtolower($row['type'] ?? ''));

        $kpiIndex    = null;
        $kpi         = null;
        $reviewPeriod = 1;
        // KPI goal yang sama (nama/weightage/type) tapi Review Period / Calc Method-nya kosong
        $incompleteGoalKpi = false;
        $candidates = [];

        foreach ($formData as $indexForm => $item) {
            $goalKpi        = Str::of($item['kpi'] ?? '')->replaceMatches('/\s+/', ' ')->trim()->lower()->value();
            $goalWeightage  = $this->normalizeWeightage($item['weightage'] ?? null);
            $goalType       = trim(strtolower($item['type'] ?? ''));

            if ($goalKpi !== $excelKpi || $goalWeightage !== $excelWeightage || $goalType !== $excelType) {
                continue;
            }

            // Goal belum lengkap: jangan dicocokkan dengan isian Excel. Dulu kosong vs kosong dianggap
            // cocok (dan review period kosong dianggap Monthly), sehingga achievement tersimpan ke
            // KPI yang tidak bisa dihitung.
            if (!KPIService::canTrackAchievement($item)) {
                $incompleteGoalKpi = true;
                continue;
            }

            $goalPeriod     = $this->mapReviewPeriod(trim(strtolower($item['review_period'] ?? '')));
            $goalCalcMethod = $this->normalizeCalcMethod(trim(strtolower($item['calculation_method'] ?? '')));

            if ($goalPeriod !== $excelPeriod || $goalCalcMethod !== $excelCalcMethod) {
                continue;
            }

            $candidates[$indexForm] = $item;
        }

        if ($candidates) {
            $kpiIndex     = $this->pickKpiIndex($candidates, $row, $this->matchedKpis[$goal->id] ?? []);
            $kpi          = $candidates[$kpiIndex];
            $reviewPeriod = $this->mapReviewPeriod($kpi['review_period']);
            $this->matchedKpis[$goal->id][$kpiIndex] = true;
        }

        Log::debug('Matched KPI', ['kpiIndex' => $kpiIndex, 'kpi' => $kpi]);

        if ($kpiIndex === null && $incompleteGoalKpi) {
            $message = "KPI '{$kpiName}': Review Period / Calculation Method pada goal masih kosong. Lengkapi goal terlebih dahulu (Import Goals) sebelum import achievement.";
            Log::warning($message, ['employee_id' => $employeeId]);
            $this->transactions[] = [
                'status'      => 'ERROR',
                'employee_id' => $employeeId,
                'kpi'         => $kpiName,
                'message'     => $message,
            ];
            continue;
        }

        if ($kpiIndex === null || !$kpi) {
            Log::warning("KPI not found: {$kpiName} ({$employeeId})", [
                'excel_period'      => $excelPeriod,
                'excel_calc_method' => $excelCalcMethod,
                'excel_weightage'   => $excelWeightage,
                'excel_type'        => $excelType,
            ]);
            $this->transactions[] = [
                'status'      => 'ERROR',
                'employee_id' => $employeeId,
                'kpi'         => $kpiName,
                'message'     => "KPI '{$kpiName}' tidak ditemukan. Pastikan Weightage, Type, Review Period, dan Calculation Method sesuai dengan data goal.",
            ];
            continue;
        }

        $kpiId = $kpi['kpi_id'] ?? null;
        if (!$kpiId) {
            $kpiId = (string) Str::uuid();
            $formData[$kpiIndex]['kpi_id'] = $kpiId;
            $goal->form_data = json_encode($formData);
            $goal->save();
        }

        $monthColumns = [
            'jan' => 1,  'feb' => 2,  'mar' => 3,
            'apr' => 4,  'may' => 5,  'jun' => 6,
            'jul' => 7,  'aug' => 8,  'sep' => 9,
            'oct' => 10, 'nov' => 11, 'dec' => 12,
        ];

        foreach ($monthColumns as $column => $month) {
            if ($month % $reviewPeriod !== 0) {
                continue;
            }

            $value = $row[$column] ?? null;
            $this->rows[] = [
                'goal_id'     => $goal->id,
                'employee_id' => $employeeId,
                'kpi_id'      => $kpiId,
                'kpi'         => $kpiName,
                'month'       => $month,
                'value'       => ($value === null || trim((string)$value) === '')
                    ? null
                    : $this->kpiService->normalizeExcelDecimal($value),
            ];
        }
    }
}

/**
 * Satu goal bisa punya beberapa KPI dengan nama, weightage, type, review period dan calc method
 * yang sama (mis. dua "Improvement" 10%). Bedakan lewat deskripsi lalu target; kalau masih sama,
 * ambil KPI yang belum terisi oleh baris Excel sebelumnya (urutan template = urutan goal).
 */
protected function pickKpiIndex(array $candidates, $row, array $used): int|string
{
    $text   = fn ($value) => Str::of((string) $value)->replaceMatches('/\s+/', ' ')->trim()->lower()->value();
    $number = fn ($value) => is_numeric($value) ? (string) round((float) $value, 2) : $text($value);

    $filters = [
        fn ($item, $index) => $text($item['description'] ?? '') === $text($row['kpi_descriptions'] ?? ''),
        fn ($item, $index) => $number($item['target'] ?? '') === $number($row['annual_target'] ?? ''),
        fn ($item, $index) => !isset($used[$index]),
    ];

    foreach ($filters as $filter) {
        // Filter yang tidak cocok dengan satu pun kandidat diabaikan (mis. deskripsi diubah user)
        $candidates = array_filter($candidates, $filter, ARRAY_FILTER_USE_BOTH) ?: $candidates;
    }

    return array_key_first($candidates);
}

/**
 * Samakan format weightage: 50, "50.00", "50%" dan 0.5 (sel Excel berformat persen) => "50".
 * Minimum weightage goal adalah 5%, jadi nilai <= 1 pasti pecahan dari persen.
 */
protected function normalizeWeightage($weightage): string
{
    $raw    = trim((string) $weightage);
    $number = str_replace(',', '.', trim(str_replace('%', '', $raw)));

    if (!is_numeric($number)) {
        return $raw;
    }

    $number = (float) $number;

    if ($number > 0 && $number <= 1 && !str_contains($raw, '%')) {
        $number *= 100;
    }

    return (string) round($number, 2);
}

protected function normalizeCalcMethod(string $method): string
{
    return KPIService::normalizeCalcMethod($method) ?? '';
}

    /**
     * Save imported data into database
     */
    public function saveToDatabase(): void
    {
        DB::beginTransaction();

        try {

            foreach ($this->rows as $row) {

                $goal = Goal::find($row['goal_id']);

                if (!$goal) {
                    continue;
                }

                $employeeId = $goal->employee_id;

                $approverId = $this->kpiService->layerApproval($employeeId);

                $status = $employeeId != Auth::user()->employee_id
                    ? 'Approved'
                    : 'Pending';

                $existing = KPIAchievement::where('goal_id', $row['goal_id'])
                    ->where('kpi_id', $row['kpi_id'])
                    ->where('month', $row['month'])
                    ->first();

                // delete jika kosong
                if (
                    ($row['value'] === null
                    || trim((string)$row['value']) === '')
                    && $existing
                ) {

                Log::debug('Delete jika kosong', ['processed_rows' => $row['value']]);
                    
                    KPIAchievementSnapshotService::insertOne(
                        $existing,
                        Auth::user()->employee_id,
                        Auth::id()
                        );
                        
                    $existing->delete();

                    continue;
                }

                if (
                    (
                        $row['value'] === null
                        || trim((string)$row['value']) === ''
                    )
                    && !$existing
                ) {

                    Log::debug(
                        'Skip jika kosong',
                        [
                            'value' => $row['value'],
                            'month' => $row['month'],
                            'kpi' => $row['kpi'],
                        ]
                    );

                    continue;
                }

                // skip jika bulan belum masuk
                if ($row['month'] > now()->month) {

                    $this->transactions[] = [
                        'status' => 'SUCCESS',
                        'employee_id' => $employeeId,
                        'kpi' => $row['kpi'] ?? null,
                        'message' => sprintf(
                            'Month %s skipped because period not reached',
                            $row['month']
                        ),
                    ];

                    continue;
                }

                if ($existing) {

                    KPIAchievementSnapshotService::insertOne(
                        $existing,
                        Auth::user()->employee_id,
                        Auth::id()
                    );

                    $existing->value = $row['value'];
                    $existing->approval_status = $status;
                    $existing->current_approver_employee_id = $approverId;

                    if($status == 'Pending'){
                        $existing->created_by = Auth::id();
                    }

                    if ($status === 'Approved') {
                        $existing->approval_date = now();
                    } else {
                        $existing->approval_date = null;
                    }

                    $existing->save();

                    $this->transactions[] = [
                        'status' => 'SUCCESS',
                        'employee_id' => $employeeId,
                        'kpi' => $row['kpi'] ?? null,
                    ];

                } else {

                    $achievement = new KPIAchievement();
                    $achievement->goal_id = $row['goal_id'];
                    $achievement->kpi_id = $row['kpi_id'];
                    $achievement->month = $row['month'];
                    $achievement->value = $row['value'];
                    $achievement->approval_status = $status;
                    $achievement->current_approver_employee_id = $approverId;
                    $achievement->created_by = Auth::id();

                    if ($status === 'Approved') {
                        $achievement->approval_date = now();
                    }

                    $achievement->save();

                    KPIAchievementSnapshotService::insertOne(
                        $achievement,
                        Auth::user()->employee_id,
                        Auth::id()
                    );

                    $this->transactions[] = [
                        'status' => 'SUCCESS',
                        'employee_id' => $employeeId,
                        'kpi' => $row['kpi'] ?? null,
                    ];
                }
            }

            DB::commit();

        } catch (\Throwable $e) {

            DB::rollBack();

            $this->transactions[] = [
                'status' => 'ERROR',
                'employee_id' => $row['employee_id'] ?? null,
                'kpi' => $row['kpi'] ?? null,
                'message' => $e->getMessage(),
            ];

            // Log::error('Achievement import failed', [
            //     'message' => $e->getMessage(),
            //     'line' => $e->getLine(),
            //     'file' => $e->getFile(),
            // ]);

            throw $e;
        }
    }

    /**
     * Save import logs / transaction logs
     */
    public function saveTransaction(): void
    {
        $successEmployees = [];
        $errorEmployees = [];

        foreach ($this->transactions as $transaction) {

            $employeeId = $transaction['employee_id'] ?? null;

            if (!$employeeId) {
                continue;
            }

            if (($transaction['status'] ?? null) === 'SUCCESS') {

                $successEmployees[$employeeId] = true;

            } elseif (($transaction['status'] ?? null) === 'ERROR') {

                $errorEmployees[$employeeId] = true;
            }
        }

        $detailErrors = array_filter(
            $this->transactions,
            fn ($item) => ($item['status'] ?? null) === 'ERROR'
        );

        if (! empty($detailErrors)) {
            Log::warning('Achievement import finished with errors.', [
                'file' => $this->filePath,
                'submit_by' => Auth::id(),
                'rows' => array_values($detailErrors),
            ]);
        }

        AchievementImportTransaction::create([
            'success' => count($successEmployees),

            'error' => count($errorEmployees),

            'detail_error' => \App\Support\ImportErrorLog::encode($detailErrors),

            'file_uploads' => $this->filePath,

            'submit_by' => Auth::id(),
        ]);

        // Log::info('Achievement import transaction saved', [
        //     'success_employee_count' => count($successEmployees),
        //     'error_employee_count' => count($errorEmployees),
        // ]);
    }

    /**
     * Mapping review period
     */
    protected function mapReviewPeriod($period): int
    {
        return match (strtolower($period)) {
            '1', 'monthly' => 1,

            '2',
            'bi-monthly',
            'bimonthly',
            'bi monthly' => 2,

            '3', 'quarterly' => 3,

            '6', 'semester' => 6,

            '12',
            'annual' => 12,

            default => 1,
        };
    }

    public function validateImportPermission(): void
    {
        if ($this->type !== 'self') {
            return;
        }

        $successEmployeeIds =
            collect($this->rows)
            ->pluck('employee_id')
            ->unique()
            ->values();

        if ($successEmployeeIds->isEmpty()) {

            // Tampilkan alasan sebenarnya (KPI belum lengkap / tidak cocok / bukan miliknya) kalau ada
            $reasons = collect($this->transactions)
                ->where('status', 'ERROR')
                ->pluck('message')
                ->filter()
                ->unique();

            if ($reasons->isNotEmpty()) {
                $more = $reasons->count() - 3;

                throw new \Exception(
                    $reasons->take(3)->implode(' | ').($more > 0 ? " (+{$more} error lainnya)" : '')
                );
            }

            throw new \Exception(
                'No matching employee data found. Please use your own achievement template.'
            );
        }
    }

}