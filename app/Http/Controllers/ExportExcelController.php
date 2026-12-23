<?php

namespace App\Http\Controllers;

use App\Exports\AchievementExport;
use App\Exports\AchievementReportExport;
use App\Exports\EmployeeDetailExport;
use App\Exports\EmployeeExport;
use App\Exports\GoalExport;
use App\Exports\InitiatedExport;
use App\Exports\NotInitiatedExport;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\EmployeepaExport;
use App\Models\Goal;
use App\Models\KPIAchievement;
use App\Services\AppService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
class ExportExcelController extends Controller
{
    /**
     * Cek apakah file hasil export sudah tersedia di disk 'public'.
     * Dulu closure di routes/web.php — dipindah supaya route bisa di-cache.
     */
    public function checkFile(Request $request)
    {
        return response()->json([
            'exists' => Storage::disk('public')->exists($request->file),
        ]);
    }

    protected $permissionGroupCompanies;
    protected $permissionCompanies;
    protected $permissionLocations;
    protected $roles;
    protected $appService;
    
    public function __construct(AppService $appService)
    {
        $this->roles = Auth::user()->roles;
        $this->appService = $appService;
        
        $restrictionData = [];

        if(!$this->roles->isEmpty()){
            $restrictionData = json_decode($this->roles->first()->restriction, true);
        }
        
        $this->permissionGroupCompanies = $restrictionData['group_company'] ?? [];
        $this->permissionCompanies = $restrictionData['contribution_level_code'] ?? [];
        $this->permissionLocations = $restrictionData['work_area_code'] ?? [];
    }

    public function export(Request $request) 
    {
        $reportType = $request->export_report_type;
        $groupCompany = $request->export_group_company;
        $company = $request->export_company;
        $location = $request->export_location;
        $period = $request->export_period;

        $permissionGroupCompanies = $this->permissionGroupCompanies;
        $permissionCompanies = $this->permissionCompanies;
        $permissionLocations = $this->permissionLocations;

        $admin = 0;

        if($reportType === 'Goal'){
            $goal = new GoalExport($period, $groupCompany, $location, $company, $admin, $permissionLocations, $permissionCompanies, $permissionGroupCompanies);
            return Excel::download($goal, 'goals.xlsx');
        }
        if($reportType === 'Employee'){
            $employee = new EmployeeExport($groupCompany, $location, $company, $permissionLocations, $permissionCompanies, $permissionGroupCompanies);
            return Excel::download($employee, 'employee.xlsx');
        }
        return;
    }

    public function exportAdmin(Request $request) 
    {
        $reportType = $request->export_report_type;
        $period = $request->export_period;

        $groupCompany = $request->export_group_company ? explode(',', $request->export_group_company) : [];
        $company = $request->export_company ? explode(',', $request->export_company) : [];
        $location = $request->export_location ? explode(',', $request->export_location) : [];

        if (!$reportType) abort(400, 'Report type is required');
        if (!$period) abort(400, 'Period is required');

        $permissionGroupCompanies = $this->permissionGroupCompanies;
        $permissionCompanies = $this->permissionCompanies;
        $permissionLocations = $this->permissionLocations;

        $admin = 1;

        return match ($reportType) {
            'Goal' => Excel::download(new GoalExport($period, $groupCompany, $location, $company, $admin, $permissionLocations, $permissionCompanies, $permissionGroupCompanies), 'goals.xlsx'),
            
            'Employee' => Excel::download(new EmployeeExport($groupCompany, $location, $company, $permissionLocations, $permissionCompanies, $permissionGroupCompanies), 'employee.xlsx'),
            
            'EmployeePA' => Excel::download(new EmployeepaExport($groupCompany, $location, $company, $permissionLocations, $permissionCompanies, $permissionGroupCompanies), 'employeePA.xlsx'),
            
            'Achievement' => $this->processAchievementSync(
                $groupCompany, $location, $company, $period,
                $permissionLocations, $permissionCompanies, $permissionGroupCompanies
            ),

            default => abort(400, 'Invalid report type'),
        };
    }

    /**
     * Membuat file Excel secara sinkronus (langsung) dan membalas JSON
     * agar JS di front-end bisa segera melakukan download.
     */
    private function processAchievementSync(
        $groupCompany, 
        $location, 
        $company, 
        $period,
        $permissionLocations, 
        $permissionCompanies, 
        $permissionGroupCompanies
    ) {
        // Nama file dengan timestamp agar tidak bentrok
        $fileName = 'exports/achievement_' . now()->format('Ymd_His') . '.xlsx';

        // Report memuat semua karyawan (belasan ribu baris). Satu objek per sel:
        // tanpa cycle GC penulisannya jauh lebih cepat (sama dengan
        // ExportAppraisalDetails).
        ini_set('memory_limit', '1G');
        set_time_limit(300);
        $gcWasEnabled = gc_enabled();
        gc_disable();

        try {
            // 1. Eksekusi penyimpanan file ke disk 'public'
            // Pastikan AchievementReportExport sudah TIDAK menggunakan ShouldQueue
            Excel::store(
                new AchievementReportExport(
                    $groupCompany, 
                    $location, 
                    $company, 
                    $period,
                    $permissionLocations, 
                    $permissionCompanies, 
                    $permissionGroupCompanies
                ),
                $fileName,
                'public'
            );

            // 2. Debugging: Log path absolut untuk memastikan filenya benar-benar ada di server
            $fullPath = storage_path('app/public/' . $fileName);
            Log::info('File berhasil dibuat di: ' . $fullPath);
            Log::info('Verifikasi fisik file: ' . (file_exists($fullPath) ? 'ADA' : 'TIDAK DITEMUKAN'));

            // 3. Balas dengan JSON yang diharapkan oleh front-end JS
            return response()->json([
                'status' => 'queued', // Tetap 'queued' agar JS tetap memproses langkah berikutnya
                'file' => $fileName
            ]);

        } catch (\Throwable $e) {
            // Log jika terjadi kegagalan pembuatan file
            Log::error('Gagal membuat file Excel: ' . $e->getMessage());
            
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal membuat file: ' . $e->getMessage()
            ], 500);
        } finally {
            if ($gcWasEnabled) {
                gc_enable();
            }
        }
    }

    public function notInitiated(Request $request) 
    {
        $employee_id = $request->employee_id;
        $period = $request->filterYear;

        $data = new NotInitiatedExport($employee_id, $period);
        return Excel::download($data, 'import_team_goals.xlsx');
    }

    public function initiated(Request $request) 
    {
        $employee_id = $request->employee_id;
        $period = $request->filterYear;

        $data = new InitiatedExport($employee_id, $period);
        return Excel::download($data, 'employee_initiated_goals.xlsx');
    }

    public function achievement(Request $request)
    {
        try {
            $request->validate(
                [
                    'employee_id' => 'required|array|min:1',
                    'employee_id.*' => 'required|string',
                    'filterYear' => 'required'
                ],
                [
                    'employee_id.required' => 'No Employees have approved Goals data.',
                    'employee_id.array' => 'Data is invalid.',
                    'employee_id.min' => 'No employee selected.',
                    'employee_id.*.required' => 'No Employees have approved Goals data.',
                    'filterYear.required' => 'Please select the Period.'
                ]
            );

            $employeeId = $request->employee_id;
            $period = $request->filterYear;
            

            $goals = Goal::query()
                ->with('employee')
                ->where('period', $period)
                ->where('form_status', 'Approved')
                ->whereIn('employee_id', $employeeId)
                ->get();

            if ($goals->isEmpty()) {
                return back()->with('error', ['message' => 'No approved goals found']);
            }

            $data = collect();

            foreach ($goals as $goal) {
                $formData = json_decode($goal->form_data, true);

                if (!$formData || !is_array($formData)) {
                    throw new \Exception(sprintf('Invalid goal data for employee %s', $goal->employee_id));
                }

                // 1. Extract all KPI IDs, safely filtering out nulls for the query array
                $kpiIds = collect($formData)->pluck('kpi_id')->filter()->toArray();
                
                // 2. Fetch ALL achievements for this goal in exactly ONE database query
                $allAchievements = KPIAchievement::query()
                    ->where('goal_id', $goal->id)
                    ->where(function ($query) use ($kpiIds) {
                        $query->whereIn('kpi_id', $kpiIds)
                              ->orWhereNull('kpi_id');
                    })
                    ->get()
                    ->groupBy(['kpi_id', 'month']); 
                
                // 3. Process the form data loop
                foreach ($formData as $kpi) {
                    $kpiId = $kpi['kpi_id'] ?? null;
                
                    // Grab the pre-fetched achievements for this specific kpi_id (or null).
                    $achievements = $allAchievements->get($kpiId, collect());
                
                    $data->push((object)[
                        'employee_id'        => $goal->employee_id,
                        'employee'           => $goal->employee,
                        'kpi'                => $kpi['kpi'] ?? null,
                        'description'        => $kpi['description'] ?? null,
                        'target'             => $kpi['target'] ?? null,
                        'uom'                => $kpi['uom'] ?? null,
                        'custom_uom'         => $kpi['custom_uom'] ?? null,
                        'weightage'          => $kpi['weightage'] ?? null,
                        'type'               => $kpi['type'] ?? null,
                        'review_period'      => $kpi['review_period'] ?? null,
                        'calculation_method' => $kpi['calculation_method'] ?? null,
                        
                        // Added ->first() here to pull the single model out of the month's group
                        'jan'                => $achievements->get(1)?->first()?->value ?? null,
                        'feb'                => $achievements->get(2)?->first()?->value ?? null,
                        'mar'                => $achievements->get(3)?->first()?->value ?? null,
                        'apr'                => $achievements->get(4)?->first()?->value ?? null,
                        'may'                => $achievements->get(5)?->first()?->value ?? null,
                        'jun'                => $achievements->get(6)?->first()?->value ?? null,
                        'jul'                => $achievements->get(7)?->first()?->value ?? null,
                        'aug'                => $achievements->get(8)?->first()?->value ?? null,
                        'sep'                => $achievements->get(9)?->first()?->value ?? null,
                        'oct'                => $achievements->get(10)?->first()?->value ?? null,
                        'nov'                => $achievements->get(11)?->first()?->value ?? null,
                        'dec'                => $achievements->get(12)?->first()?->value ?? null,
                    ]);
                }
            }

            if ($data->isEmpty()) {
                return back()->with('error', ['message' => 'No achievement data found']);
            }

            return Excel::download(new AchievementExport($data), 'team_achievement.xlsx');

        } catch (\Throwable $e) {
            Log::error('Achievement Export Error', [
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            return back()->with('error', ['message' => $e->getMessage()]);
        }
    }

    public function myAchievement(Request $request)
    {
        $employeeId = $request->employee_id;
        $period = $request->filterYear;

        $goals = Goal::query()
            ->with('employee')
            ->where('employee_id', $employeeId)
            ->where('period', $period)
            ->where('form_status', 'Approved')
            ->get();

        $data = collect();

        foreach ($goals as $goal) {
            $formData = is_array($goal->form_data) ? $goal->form_data : json_decode($goal->form_data, true);

            if (!$formData) continue;

            foreach ($formData as $kpi) {
                $kpiId = $kpi['kpi_id'] ?? null;

                // Goal lama / hasil import belum punya kpi_id (baru dibuat saat import achievement).
                // KPI-nya tetap harus muncul di template, hanya belum punya achievement.
                $achievements = $kpiId
                    ? KPIAchievement::query()
                        ->where('goal_id', $goal->id)
                        ->where('kpi_id', $kpiId)
                        ->get()
                        ->keyBy('month')
                    : collect();

                $data->push((object)[
                    'employee_id' => $goal->employee_id,
                    'employee' => $goal->employee,
                    'kpi' => $kpi['kpi'] ?? null,
                    'description' => $kpi['description'] ?? null,
                    'target' => $kpi['target'] ?? null,
                    'uom' => $kpi['uom'] ?? null,
                    'custom_uom' => $kpi['custom_uom'] ?? null,
                    'weightage' => $kpi['weightage'] ?? null,
                    'type' => $kpi['type'] ?? null,
                    'review_period' => $kpi['review_period'] ?? null,
                    'calculation_method' => $kpi['calculation_method'] ?? null,
                    'jan' => $achievements[1]->value ?? null,
                    'feb' => $achievements[2]->value ?? null,
                    'mar' => $achievements[3]->value ?? null,
                    'apr' => $achievements[4]->value ?? null,
                    'may' => $achievements[5]->value ?? null,
                    'jun' => $achievements[6]->value ?? null,
                    'jul' => $achievements[7]->value ?? null,
                    'aug' => $achievements[8]->value ?? null,
                    'sep' => $achievements[9]->value ?? null,
                    'oct' => $achievements[10]->value ?? null,
                    'nov' => $achievements[11]->value ?? null,
                    'dec' => $achievements[12]->value ?? null,
                ]);
            }
        }

        return Excel::download(new AchievementExport($data), 'my_achievement.xlsx');
    }

    public function exportreportemp() 
    {
        return Excel::download(new EmployeeDetailExport, 'employees_detail.xlsx');
    }
}