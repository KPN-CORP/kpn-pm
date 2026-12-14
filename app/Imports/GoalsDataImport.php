<?php

namespace App\Imports;

use App\Services\KPIService;
use App\Models\Appraisal;
use App\Models\ApprovalLayer;
use App\Models\Employee;
use App\Support\ImportErrorLog;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToModel;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class GoalsDataImport implements SkipsEmptyRows, ToModel, WithHeadingRow
{
    public $successCount = 0; // Hitungan data berhasil

    public $errorCount = 0;   // Hitungan data gagal

    public $filePath;

    public $employeesData = []; // Untuk menyimpan semua data berdasarkan employee_id

    public $detailError = [];

    // employee_id yang punya baris gagal validasi; goal karyawan ini tidak disimpan
    // agar goal lama tidak diganti dengan KPI yang tidak lengkap
    public $failedEmployees = [];

    public function __construct($filePath)
    {
        $this->filePath = $filePath;
    }

    /**
     * Mapping data Excel ke model.
     */
    public function model(array $row)
    {
        Log::info('Processing row: ', $row);

        try {

            static $headersChecked = false;

            if (! $headersChecked) {
                $headers = collect($row)->keys();
                $expectedHeaders = ['employee_id', 'employee_name', 'category', 'kpi', 'target', 'uom', 'weightage', 'type', 'description', 'current_approver_id', 'period'];

                if (! collect($expectedHeaders)->diff($headers)->isEmpty()) {
                    throw ValidationException::withMessages([
                        'error' => 'Invalid excel format. The header must contain Employee_ID, Employee_Name, KPI, Target, UOM, Weightage, Type, Description, Current Approver ID, Period.',
                    ]);
                }

                $headersChecked = true;
            }

            // Kolom wajib kosong/tidak valid: tandai baris gagal, lanjut ke baris berikutnya
            $requiredCheck = Validator::make($row, $this->rules());

            if ($requiredCheck->fails()) {
                $message = 'Required column(s) empty or invalid: '.implode(', ', $requiredCheck->errors()->keys()).
                    (empty($row['kpi']) ? '' : ' (KPI: '.$row['kpi'].')');
                Log::info('Row skipped. '.$message, ['employee_id' => $row['employee_id'] ?? null]);

                $this->detailError[] = [
                    ...$row,
                    'error' => $message,
                ];

                $employeeId = $row['employee_id'] ?? null;

                if (empty($employeeId)) {
                    $this->errorCount++;
                } elseif (! isset($this->failedEmployees[$employeeId])) {
                    $this->failedEmployees[$employeeId] = true;
                    $this->errorCount++;
                }

                return;
            }

            $validate = Validator::make($row, [
                'employee_id' => 'digits:11', // Ensure employee_id is exactly 11 digits
                'weightage' => 'required|numeric|min:0.05|max:1.00',
            ]);

            if ($validate->fails()) {
                $errors = $validate->errors(); // Get validation errors

                // Check if 'employee_id' has errors
                if ($errors->has('employee_id')) {
                    $this->detailError[] = [
                        ...$row,
                        'error' => 'Employee ID must contain 11 digits.', // Get the first error message
                    ];
                }

                // Check if 'weightage' has errors
                if ($errors->has('weightage')) {
                    $this->detailError[] = [
                        ...$row,
                        'error' => 'Weightage must be in percent minimum 5% and maximum 100%.', // Separate messages
                    ];
                }
            }

            $path = base_path('resources/goal.json');

            // Check if the JSON file exists
            if (! File::exists($path)) {
                abort(500, 'JSON file does not exist.');
            }

            // Read the contents of the JSON file
            $options = json_decode(File::get($path), true);

            $uomOption = $options['UoM'];

            $validUoms = collect($uomOption)->flatten()->all();

            if (in_array($row['uom'], $validUoms, true)) {
                $uom = $row['uom'];
                $custom_uom = null;
            } else {
                $uom = 'Other';
                $custom_uom = $row['uom'];
            }

            $employeeId = $row['employee_id'];

            $employeeExist = Employee::where('employee_id', $employeeId)
                ->exists();

            if (! $employeeExist) {
                $message = 'Employee : '.$row['employee_name'].' with ID '.$employeeId.' not exist.';
                Log::info($message);

                $this->detailError[] = [
                    ...$row,
                    'error' => $message,
                ];

                $this->errorCount++;

                return;
            }

            // Simpan data KPI ke array berdasarkan employee_id
            if (! isset($this->employeesData[$employeeId])) {
                $this->employeesData[$employeeId] = [
                    'employee_name' => $row['employee_name'],
                    'category' => $row['category'],
                    'form_data' => [],
                    'current_approval_id' => $row['current_approver_id'],  // Menyimpan langsung current_approval_id
                    'period' => $row['period'],  // Menyimpan langsung period
                ];
            }
            $reviewPeriod = $this->mapReviewPeriod(
                $row['review_period']
            );
            // Tambahkan data KPI ke form_data
            $this->employeesData[$employeeId]['form_data'][] = [
                'kpi' => $row['kpi'],
                'target' => $row['target'],
                'uom' => $uom,
                'weightage' => $row['weightage'] * 100,
                'description' => $row['description'],
                'type' => $row['type'],
                'review_period' => $reviewPeriod,
                'calculation_method' => KPIService::normalizeCalcMethod($row['calculation_method'] ?? null), // simpan value (max), bukan label Excel (Max)
                'custom_uom' => $custom_uom,
            ];
        } catch (Exception $e) {
            Log::error('Error processing row: '.$e->getMessage());
            $this->errorCount++;
            $this->detailError[] = [
                ...$row,
                'error' => $e->getMessage(),
            ];
        }
    }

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

    public function saveToDatabase()
    {
        ksort($this->employeesData, SORT_NUMERIC);

        foreach ($this->employeesData as $employeeId => $data) {

            // Sudah dihitung & dicatat errornya di model()
            if (isset($this->failedEmployees[$employeeId])) {
                Log::info("Employee ID: $employeeId skipped because some rows failed validation.");

                continue;
            }

            DB::beginTransaction();

            try {

                $approvalRequests = DB::table('approval_requests')
                    ->where('employee_id', $employeeId)
                    ->where('category', $data['category'])
                    ->where('period', $data['period'])
                    ->whereNull('deleted_at')
                    ->first(); // Get the list of IDs

                $current_approval_id = $data['current_approval_id'] != '-' ? $data['current_approval_id'] : $approvalRequests->current_approval_id;

                $existLayer = ApprovalLayer::where('approver_id', $current_approval_id)
                    ->where('employee_id', $employeeId)->max('layer');

                if (! $existLayer) {
                    $message = 'Cannot find Layer ID : '.$current_approval_id." on Employee ID: $employeeId.";
                    Log::info($message);

                    $this->detailError[] = [
                        ...$data,
                        'employee_id' => $employeeId,
                        'error' => $message,
                    ];

                    $this->errorCount++;
                    DB::rollBack();

                    continue;
                }

                $existsInAppraisals = Appraisal::where('employee_id', $employeeId)
                    ->where('period', $data['period'])
                    ->exists();

                if ($existsInAppraisals) {
                    $message = "Employee ID: $employeeId already has appraisal data.";
                    Log::info($message);

                    $this->detailError[] = [
                        ...$data,
                        'employee_id' => $employeeId,
                        'error' => $message,
                    ];

                    $this->errorCount++;
                    DB::rollBack();

                    continue;
                }

                $totalWeightage = 0;

                // Decode form_data if it's a JSON string
                $formData = is_string($data['form_data']) ? json_decode($data['form_data'], true) : $data['form_data'];

                if (! is_array($formData)) {
                    continue; // Skip if form_data is not valid
                }

                // Loop through each KPI entry and sum the weightage
                foreach ($formData as $entry) {
                    $totalWeightage += (float) ($entry['weightage'] ?? 0); // Ensure float conversion
                }

                // Validate if total weightage is exactly 100
                if ($totalWeightage !== 100.0) {
                    $message = "Total weightage for Employee ID $employeeId must be 100%. Current total: $totalWeightage%";
                    Log::info($message);

                    $this->detailError[] = [
                        ...$data,
                        'employee_id' => $employeeId,
                        'error' => $message,
                    ];

                    $this->errorCount++;
                    DB::rollBack();

                    continue;
                }

                $formId = Str::uuid();

                Log::info('Preparing to insert data for Employee ID: '.$employeeId, [
                    'form_data' => $data['form_data'],
                ]);

                Log::info('Starting transaction for Employee ID: '.$employeeId);

                Log::info('Deleting old data for Employee ID: '.$employeeId);
                DB::table('goals')
                    ->where('employee_id', $employeeId)
                    ->where('category', $data['category'])
                    ->where('period', $data['period'])
                    ->update(['deleted_at' => now()]);
                Log::info('Old data deleted for Employee ID: '.$employeeId);

                Log::info('Data for Employee ID: '.$employeeId, $data);
                DB::table('goals')->insert([
                    'id' => $formId,
                    'employee_id' => $employeeId,
                    'category' => $data['category'],
                    'form_data' => json_encode($data['form_data']),
                    'form_status' => 'Approved',
                    'period' => $data['period'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                Log::info('Old goals updated for Employee ID: '.$employeeId);

                // Soft delete approvals linked to these requests
                if (! empty($approvalRequests->id)) {
                    DB::table('approvals')
                        ->where('request_id', $approvalRequests->id)
                        ->update(['deleted_at' => now()]);

                    DB::table('approval_requests')
                        ->where('id', $approvalRequests->id)
                        ->update(['deleted_at' => now()]);
                }

                $empId = Employee::where('employee_id', $employeeId)->pluck('id')->first();

                if ($empId) {
                    Log::info('Employee ID found for Employee ID: '.$employeeId.'. EmpId: '.$empId);
                } else {
                    Log::error('No Employee record found for Employee ID: '.$employeeId);
                }

                $requestId = DB::table('approval_requests')->insertGetId([
                    'form_id' => $formId,  // Gunakan UUID yang sama
                    'category' => 'Goals',
                    'current_approval_id' => $current_approval_id,
                    'employee_id' => $employeeId,
                    'status' => 'Approved',
                    'messages' => 'import by admin',
                    'period' => $data['period'],
                    'created_by' => $empId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                // Use the request ID in the approvals table
                DB::table('approvals')->insert([
                    'request_id' => $requestId,  // Use the stored ID
                    'approver_id' => $current_approval_id,
                    'status' => 'Approved',
                    'created_by' => $empId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::commit();

                $this->successCount++;
                Log::info('Data inserted for Employee ID: '.$employeeId);

            } catch (Exception $e) {
                DB::rollBack();

                Log::error('Error inserting data for Employee ID: '.$employeeId.'. Error: '.$e->getMessage());

                $this->errorCount++;
                $this->detailError[] = [
                    ...$data,
                    'employee_id' => $employeeId,
                    'error' => $e->getMessage(),
                ];
            }
        }
    }

    public function rules(): array
    {
        Log::info('Validating Excel data 2...');

        return [
            'employee_id' => 'required|string',
            'employee_name' => 'required|string',
            'category' => 'required|string',
            'kpi' => 'required|string',
            'target' => 'required|numeric',
            'uom' => 'required|string',
            'weightage' => 'required|numeric',
            'type' => 'required|string',
        ];
    }

    public function saveTransaction()
    {
        $filePathWithoutPublic = str_replace('public/', '', $this->filePath);

        $this->logFailedRows();

        // Hanya simpan employee_id + pesan error (yang ditampilkan di modal).
        // Baris lengkap (termasuk form_data) sudah tercatat di log; menyimpannya
        // di sini membuat kolom TEXT (64KB) overflow saat banyak karyawan gagal.
        $detailError = collect($this->detailError)
            ->map(fn ($e) => [
                'employee_id' => $e['employee_id'] ?? null,
                'employee_name' => $e['employee_name'] ?? null,
                'error' => $e['error'] ?? null,
            ])
            ->values()
            ->all();

        DB::table('goals_import_transactions')->insert([
            'success' => $this->successCount,
            'error' => $this->errorCount,
            'detail_error' => ImportErrorLog::encode($detailError),
            'file_uploads' => $filePathWithoutPublic,
            'submit_by' => Auth::id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Baris yang gagal dicatat ke log, tidak disimpan sebagai file.
     */
    protected function logFailedRows(): void
    {
        if (empty($this->detailError)) {
            return;
        }

        Log::warning('Goals import finished with errors.', [
            'file' => $this->filePath,
            'submit_by' => Auth::id(),
            'success' => $this->successCount,
            'error' => $this->errorCount,
            'rows' => $this->detailError,
        ]);
    }
}
