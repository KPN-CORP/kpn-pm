<?php

namespace App\Http\Controllers\Admin;

use App\Exports\GoalExport;
use App\Exports\AchievementExport;
use App\Http\Controllers\Controller;
use App\Models\Approval;
use App\Models\ApprovalLayer;
use App\Models\ApprovalRequest;
use App\Models\Company;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeAppraisal;
use App\Models\Goal;
use App\Models\Location;
use App\Models\Report;
use App\Models\Schedule;
use App\Services\AchievementReportService;
use App\Services\KPIAchievementService;
use App\Services\KPIService;
use App\Support\GoalOptions;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;

class ReportController extends Controller
{
    protected $groupCompanies;
    protected $companies;
    protected $locations;
    protected $permissionGroupCompanies;
    protected $permissionCompanies;
    protected $permissionLocations;
    protected $roles;
    protected $category;
    protected $path;
    protected $kpiService;
    protected $achievementReport;
    
    public function __construct(KPIService $kpiService, AchievementReportService $achievementReport)
    {
        $this->category = 'Goals';
        $this->roles = Auth::user()->roles;
        $this->path = base_path('resources/goal.json');

        $this->kpiService = $kpiService;
        $this->achievementReport = $achievementReport;
        
        $restrictionData = [];
        if(!is_null($this->roles)){
            $restrictionData = json_decode($this->roles->first()->restriction, true);
        }
        
        $this->permissionGroupCompanies = $restrictionData['group_company'] ?? [];
        $this->permissionCompanies = $restrictionData['contribution_level_code'] ?? [];
        $this->permissionLocations = $restrictionData['work_area_code'] ?? [];

        $groupCompanyCodes = $restrictionData['group_company'] ?? [];

        $this->groupCompanies = Location::select('company_name')
            ->when(!empty($groupCompanyCodes), function ($query) use ($groupCompanyCodes) {
                return $query->whereIn('company_name', $groupCompanyCodes);
            })
            ->orderBy('company_name')->distinct()->pluck('company_name');

        $workAreaCodes = $restrictionData['work_area_code'] ?? [];

        $this->locations = Location::select('company_name', 'area', 'work_area')
            ->when(!empty($workAreaCodes) || !empty($groupCompanyCodes), function ($query) use ($workAreaCodes, $groupCompanyCodes) {
                return $query->where(function ($query) use ($workAreaCodes, $groupCompanyCodes) {
                    if (!empty($workAreaCodes)) {
                        $query->whereIn('work_area', $workAreaCodes);
                    }
                    if (!empty($groupCompanyCodes)) {
                        $query->orWhereIn('company_name', $groupCompanyCodes);
                    }
                });
            })
            ->orderBy('area')
            ->get();

        $companyCodes = $restrictionData['contribution_level_code'] ?? [];

        $this->companies = Company::select('contribution_level', 'contribution_level_code')
            ->when(!empty($companyCodes), function ($query) use ($companyCodes) {
                return $query->whereIn('contribution_level_code', $companyCodes);
            })
            ->orderBy('contribution_level_code')->get();
    }
    
    function index(Request $request) {
        $parentLink = 'Admin';
        $link = __('Report');

        $locations = Location::select('company_name', 'area', 'work_area')->orderBy('area')->get();
        $groupCompanies = Location::select('company_name')
        ->orderBy('company_name')
        ->distinct()
        ->pluck('company_name');
        $companies = Company::select('contribution_level', 'contribution_level_code')->orderBy('contribution_level_code')->get();

        $period = date('Y');

        $selectYear = Schedule::withTrashed()
        ->where('schedule_periode', '!=', $period)
        ->selectRaw('DISTINCT schedule_periode as period')
        ->orderBy('period', 'ASC')
        ->get();

        return view('reports-admin.app', compact('locations', 'companies', 'groupCompanies', 'link', 'parentLink', 'selectYear', 'period'));
    }

    /**
     * Lengkapi satu baris report Achievement: hitung KPI (actual,
     * achievement, label) dan rapikan data approver-nya.
     *
     * Dipakai bersama oleh getReportContent() dan achievementDetail().
     *
     * @param  \App\Models\Goal  $item
     * @param  array             $achievementData  hasil KPIAchievementService untuk goal ini
     * @param  \Illuminate\Support\Collection  $approvalLayers  map "employeeId-approverId" => ApprovalLayer
     */
    private function decorateAchievementGoal($item, array $achievementData, $approvalLayers)
    {

            $formData = json_decode($item->form_data, true) ?? [];

            $isEmptyAchievement = empty($achievementData);

            foreach ($formData as &$kpi) {

                $kpiId = $kpi['kpi_id'] ?? null;

                // inject monthly achievement
                $kpi['ach'] = $kpiId && isset($achievementData[$kpiId]['ach'])
                    ? $achievementData[$kpiId]['ach']
                    : array_fill(1, 12, null);

                $kpi['attachment'] = $kpiId && isset($achievementData[$kpiId]['attachment'])
                    ? $achievementData[$kpiId]['attachment']
                    : array_fill(1, 12, null);

                $kpi['approval_status'] = $kpiId && isset($achievementData[$kpiId]['approval_status'])
                    ? $achievementData[$kpiId]['approval_status']
                    : array_fill(1, 12, null);

                // ========================
                // HITUNG ACTUAL & ACHIEVEMENT
                // ========================
                // Bulan review period kosong yang sudah jatuh tempo dihitung 0
                $values = KPIService::monthlyValues($kpi, $kpi['ach'], $item->period);

                $actual = $this->kpiService->aggregate(
                    $kpi['calculation_method'] ?? 'last',
                    $values, $kpi['review_period'] ?? null
                );

                $achievementValue = $isEmptyAchievement
                    ? 0
                    : $this->kpiService->achievement(
                        $actual,
                        (float)($kpi['target'] ?? 0),
                        $kpi['type'] ?? 'Higher Better'
                    );
                
                // Dulu goal.json dibaca dari disk DI DALAM loop KPI ini,
                // jadi 500 goal x 5 KPI = ~5.000 kali File::exists +
                // File::get + json_decode untuk file statis yang sama.
                $reviewPeriodMap = GoalOptions::reviewPeriodLabels();
                $calculationMethodMap = GoalOptions::calculationMethodLabels();

                $kpi['actual'] = round($actual, 2);
                $kpi['achievement'] = round($achievementValue, 2);

                $kpi['review_period_label'] = $reviewPeriodMap[$kpi['review_period'] ?? ''] ?? '-';
                $kpi['calculation_method_label'] = $calculationMethodMap[KPIService::normalizeCalcMethod($kpi['calculation_method'] ?? null) ?? ''] ?? '-';
            }

            // inject ke item
            $item->formData = $formData;

            $achievement = $item->achievement;

            if ($achievement) {

                $achievement->formatted_created_at = Carbon::parse($achievement->created_at)->format('d M Y g:ia');
                $achievement->formatted_updated_at = Carbon::parse($achievement->updated_at)->format('d M Y g:ia');

                $approver = optional($achievement->approver);

                $achievement->name = $approver->fullname
                    ? $approver->fullname . ' (' . $approver->employee_id . ')'
                    : '-';

                $key = $item->employee_id . '-' . $achievement->current_approver_employee_id;

                $layerData = $approvalLayers->get($key);

                $achievement->approvalLayer = $layerData->layer ?? null;

                // ðŸ”¥ RE-ASSIGN BALIK
                $item->achievement = $achievement;

            } else {

                // ðŸ”¥ JANGAN SET KE RELATION LANGSUNG
                $item->setRelation('achievement', (object)[
                    'name' => '-',
                    'approvalLayer' => null,
                    'formatted_created_at' => '-',
                    'formatted_updated_at' => '-',
                    'approval_status' => '-',
                ]);
            }


        return $item;
    }

    /**
     * Isi modal detail Achievement untuk satu goal, dimuat lewat AJAX.
     *
     * Sebelumnya di-render inline untuk setiap baris report (modal berisi
     * tabel KPI x 12 bulan, jadi hampir seluruh ukuran halaman).
     * Pengecekan hak akses sama dengan goalDetail().
     */
    public function achievementDetail($goalId)
    {
        $goal = Goal::with(['employee', 'achievement.approver'])->where('id', $goalId)->firstOrFail();

        $this->authorizeAchievementGoal($goal);

        $approvalLayers = ApprovalLayer::where('employee_id', $goal->employee_id)
            ->where('layer', 1)
            ->get()
            ->keyBy(fn ($layer) => $layer->employee_id.'-'.$layer->approver_id);

        $row = $this->decorateAchievementGoal(
            $goal,
            KPIAchievementService::getByGoal($goal->id),
            $approvalLayers
        );

        return view('reports-admin.partials.achievement-detail', ['row' => $row]);
    }

    /**
     * Isi modal achievement yang diisi lewat form PA.
     */
    public function achievementPaDetail($goalId)
    {
        $goal = Goal::with('employee')->where('id', $goalId)->firstOrFail();

        $row = $this->authorizeAchievementGoal($goal);
        abort_unless($row->pa, 404);

        $goal->formData = $row->pa['kpis'];

        return view('reports-admin.partials.achievement-detail', [
            'row' => $goal,
            'paSource' => $row->pa['source'],
            'paDiffers' => $row->paDiffers,
        ]);
    }

    /**
     * Popup hanya boleh membuka goal yang juga tampil di report milik user.
     */
    private function authorizeAchievementGoal(Goal $goal)
    {
        $query = $this->achievementReport->query((int) $goal->period, [], $this->achievementRestriction());
        $rows = $this->achievementReport->withSources($query->where('g.id', $goal->id))->get();

        abort_if($rows->isEmpty(), 403);

        return $this->achievementReport->hydrate($rows)->first();
    }

    private function achievementRestriction(): array
    {
        return [
            'group_company' => $this->permissionGroupCompanies,
            'contribution_level_code' => $this->permissionCompanies,
            'work_area_code' => $this->permissionLocations,
        ];
    }

    /**
     * Endpoint server-side DataTables untuk report Achievement.
     */
    public function achievementData(Request $request)
    {
        $request->validate([
            'filterYear' => 'nullable|integer',
            'group_company' => 'nullable|array',
            'location' => 'nullable|array',
            'company' => 'nullable|array',
            'search.value' => 'nullable|string',
        ]);

        $report = $this->achievementReport;
        $period = (int) ($request->input('filterYear') ?: date('Y'));
        $query = $report->query($period, $request->only(['group_company', 'location', 'company']), $this->achievementRestriction());
        $total = (clone $query)->count();

        $report->withSources($query);
        $status = $report->statusSql();
        $createdAt = "COALESCE(k.created_at, IF($status = 'via_pa', a.created_at, NULL))";
        $updatedAt = "COALESCE(k.updated_at, IF($status = 'via_pa', a.updated_at, NULL))";

        // Tombol status di atas tabel
        $tab = $request->input('status');
        if ($tab && $tab !== 'all') {
            $query->whereRaw("$status = ?", [$tab]);
        }

        // Pencarian bebas per kata, mencakup semua kolom yang tampil.
        $statuses = ['Draft', 'Pending', 'Approved', 'Rejected', $report::VIA_PA, $report::NOT_FILLED, $report::NO_GOAL];
        $words = preg_split('/\s+/', trim((string) $request->input('search.value')), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($words as $word) {
            $like = '%'.addcslashes($word, '%_\\').'%';
            $matches = array_values(array_filter($statuses, fn ($s) => str_contains(
                mb_strtolower($report::statusLabel($s).' '.__($s)), mb_strtolower($word)
            )));

            $query->where(function ($w) use ($word, $like, $matches, $status, $createdAt, $updatedAt, $period) {
                $w->where('employees_pa.fullname', 'like', $like)
                    ->orWhere('employees_pa.employee_id', 'like', $like)
                    ->orWhereRaw("DATE_FORMAT($createdAt, '%d %b %Y %l:%i%p') LIKE ?", [$like])
                    ->orWhereRaw("DATE_FORMAT($updatedAt, '%d %b %Y %l:%i%p') LIKE ?", [$like]);

                if ($matches) {
                    $w->orWhereRaw("$status IN (".implode(',', array_fill(0, count($matches), '?')).')', $matches);
                }
                if (str_contains(mb_strtolower(__('Resigned')), mb_strtolower($word))) {
                    $w->orWhereNotNull('employees_pa.deleted_at');
                }
                if (str_contains((string) $period, $word)) {
                    $w->orWhereRaw('1 = 1');
                }
            });
        }

        $filtered = $words || ($tab && $tab !== 'all') ? (clone $query)->count() : $total;

        $orderable = [0 => 'employees_pa.fullname', 2 => $status, 4 => $createdAt, 5 => $updatedAt];
        $column = $orderable[(int) $request->input('order.0.column', 0)] ?? 'employees_pa.fullname';
        $direction = $request->input('order.0.dir') === 'desc' ? 'desc' : 'asc';
        $length = (int) $request->input('length', 50);

        $rows = $query->orderByRaw("$column $direction")
            ->orderBy('employees_pa.fullname')
            ->orderBy('employees_pa.employee_id')
            ->offset(max(0, (int) $request->input('start', 0)))
            ->limit($length > 0 ? min($length, 100) : 100)
            ->get();

        $report->hydrate($rows);
        $approvers = Employee::whereIn('employee_id', $rows->pluck('current_approver_employee_id')->filter())->pluck('fullname', 'employee_id');

        return response()->json([
            'draw' => (int) $request->input('draw'),
            'recordsTotal' => $total,
            'recordsFiltered' => $filtered,
            'data' => $rows->map(fn ($row) => $this->achievementCells($row, $period, $approvers))->all(),
        ]);
    }

    private function achievementCells($row, int $period, $approvers): array
    {
        $viaPa = $row->status === AchievementReportService::VIA_PA;
        $date = fn ($value) => $value ? Carbon::parse($value)->format('d M Y g:ia') : '-';
        $button = fn ($url, $class, $icon, $title) => '<a href="javascript:void(0)" class="btn '.$class.' btn-sm font-weight-medium btn-achievement-detail me-1"'
            .' title="'.e($title).'" data-detail-url="'.e($url).'"><i class="'.$icon.'"></i></a>';

        $details = '';
        if ($row->achievement_id) {
            $details .= $button(route('admin.reports.achievement-detail', $row->goal_id), 'btn-light', 'ri-search-line', __('Achievement'));
        }
        if ($row->pa) {
            $details .= $button(
                route('admin.reports.achievement-pa-detail', $row->goal_id),
                $row->paDiffers ? 'btn-warning' : 'btn-outline-primary',
                'ri-file-user-line',
                $row->paDiffers ? __('Achievement from PA (differs from Achievement menu)') : __('Achievement from PA')
            );
        }

        $badge = match ($row->status) {
            'Approved' => 'bg-success',
            AchievementReportService::VIA_PA => 'bg-info',
            AchievementReportService::NOT_FILLED, AchievementReportService::NO_GOAL => 'bg-light text-dark border',
            default => 'bg-secondary',
        };
        $approver = $row->current_approver_employee_id
            ? ($approvers[$row->current_approver_employee_id] ?? '-').' ('.$row->current_approver_employee_id.')'
            : '';

        return [
            '<p class="m-0">'.e($row->fullname ?? '-').' <span class="text-muted">'.e($row->employee_id).'</span>'
                .($row->deleted_at ? ' <span class="badge bg-warning text-dark">'.e(__('Resigned')).'</span>' : '').'</p>',
            $details ?: '-',
            '<span class="badge '.$badge.'" title="'.e($approver ?: AchievementReportService::statusHint($row->status)).'">'.e(AchievementReportService::statusLabel($row->status)).'</span>',
            $period,
            $date($row->ach_created_at ?? ($viaPa ? $row->pa_created_at : null)),
            $date($row->ach_updated_at ?? ($viaPa ? $row->pa_updated_at : null)),
        ];
    }

    /**
     * Pastikan karyawan ini berada dalam cakupan report milik user.
     *
     * Memakai batasan role yang sama dengan query report
     * (group_company / work_area_code / contribution_level_code). Report
     * memakai orWhereHas, jadi karyawan cocok kalau memenuhi SALAH SATU
     * batasan yang di-set; kalau role tidak punya batasan sama sekali,
     * memang boleh melihat semuanya.
     */
    private function authorizeReportEmployee($employee): void
    {
        abort_unless($employee, 404);

        $criteria = [
            'work_area_code' => $this->permissionLocations,
            'group_company' => $this->permissionGroupCompanies,
            'contribution_level_code' => $this->permissionCompanies,
        ];

        $restrictions = array_filter($criteria, fn ($values) => !empty($values));

        if (empty($restrictions)) {
            return;
        }

        foreach ($restrictions as $field => $values) {
            if (in_array($employee->{$field}, $values)) {
                return;
            }
        }

        abort(403);
    }

    /**
     * Isi modal detail Goal untuk satu karyawan, dimuat lewat AJAX.
     *
     * Sebelumnya blok ini di-render inline untuk SETIAP baris report — pada
     * report Goal 2026 itu 1.422 modal = 38 MB HTML dalam satu response.
     *
     * Hak akses memakai batasan role yang sama dengan report-nya sendiri
     * (group_company / work_area_code / contribution_level_code), supaya
     * endpoint ini tidak bisa dipakai membaca goal di luar cakupan user.
     */
    public function goalDetail($goalId)
    {
        $goal = Goal::with('employee')->where('id', $goalId)->firstOrFail();

        $employee = $goal->employee;

        $this->authorizeReportEmployee($employee);

        return view('reports-admin.partials.goal-detail', [
            'employee' => $employee,
            'formData' => json_decode($goal->form_data, true) ?? [],
        ]);
    }

    public function changesGroupCompany(Request $request)
    {
        $selectedGroupCompany = $request->input('groupCompany');

        // Initialize query to fetch locations
        $locationsQuery = Location::query();

        // Check if a specific group company is selected
        if ($selectedGroupCompany) {
            // Filter locations by the selected group company
            $locationsQuery->where('company_name', $selectedGroupCompany);
        }

        // Fetch locations based on the modified query
        $locations = $locationsQuery->get();

        // Return JSON response with locations
        return response()->json([
            'locations' => $locations,
        ]);
    }
    
    // public function getReportContent($report_type)
    public function getReportContent(Request $request)
    {
        $user = Auth::user();
        $employeeId = $user->employee_id;
        $report_type = $request->report_type;
        $period = $request->input('filterYear');
        $group_company = $request->input('group_company', []);
        $location = $request->input('location', []);
        $company = $request->input('company', []);
        // $report_type = $report_type;
        // $period = 2026;
        // $group_company = [];
        // $location = [];
        // $company = [];
        $permissionLocations = $this->permissionLocations;
        $permissionCompanies = $this->permissionCompanies;
        $permissionGroupCompanies = $this->permissionGroupCompanies;

        $filters = compact('period', 'report_type', 'group_company', 'location', 'company');

        // Start building the query
        if ($report_type === 'Goal') {
            $query = ApprovalRequest::with(['employee', 'manager', 'goal', 'initiated'])->where('category', $this->category)->whereHas('employee')->whereHas('manager')->whereHas('initiated');

            $criteria = [
                'work_area_code' => $permissionLocations,
                'group_company' => $permissionGroupCompanies,
                'contribution_level_code' => $permissionCompanies,
            ];

            $query->where(function ($query) use ($criteria) {
                foreach ($criteria as $key => $value) {
                    if ($value !== null && !empty($value)) {
                        $query->orWhereHas('employee', function ($subquery) use ($key, $value) {
                            $subquery->whereIn($key, $value);
                        });
                    }
                }
            });

            if (!empty($group_company)) {
                $query->whereHas('employee', function ($query) use ($group_company) {
                    $query->whereIn('group_company', $group_company)->orderBy('fullname');
                });
            }
            if (!empty($location)) {
                $query->whereHas('employee', function ($query) use ($location) {
                    $query->whereIn('work_area_code', $location);
                });
            }
            if (!empty($company)) {
                $query->whereHas('employee', function ($query) use ($company) {
                    $query->whereIn('contribution_level_code', $company);
                });
            }
            if (!empty($period)) {
                $query->where('period', $period);
            } else {
                $query->where('period', date('Y'));
            }

            // Apply employee filters
            $data = $query->get();

            $displayTimezone = config('app.display_timezone', 'Asia/Jakarta');

            // Satu query untuk semua layer, menggantikan satu query per baris.
            $layerMap = ApprovalLayer::layerMapFor($data->pluck('employee_id'));

            $data->map(function($item) use ($displayTimezone, $layerMap) {
                // Format created_at (disimpan UTC, ditampilkan waktu lokal)
                $createdDate = Carbon::parse($item->created_at)->timezone($displayTimezone);

                    $item->formatted_created_at = $createdDate->format('d M Y H:i');
    
                // Format updated_at (disimpan UTC, ditampilkan waktu lokal)
                $updatedDate = Carbon::parse($item->updated_at)->timezone($displayTimezone);

                    $item->formatted_updated_at = $updatedDate->format('d M Y H:i');

                // Determine name and approval layer
                if ($item->sendback_to == $item->employee->employee_id) {
                    $item->name = $item->employee->fullname . ' (' . $item->employee->employee_id . ')';
                    $item->approvalLayer = '';
                } else {
                    $item->name = $item->manager->fullname . ' (' . $item->manager->employee_id . ')';
                    $item->approvalLayer = $layerMap[$item->employee_id.'-'.$item->current_approval_id] ?? null;
                }

                return $item;
            });

            $route = 'reports-admin.goal';
        } elseif ($report_type === 'Employee') {
            $query = Employee::query()->orderBy('fullname')->whereNull('deleted_at'); // Start with Employee model

            if (!empty($group_company)) {
                    $query->whereIn('group_company', $group_company)->orderBy('fullname');
            }
            if (!empty($location)) {
                    $query->whereIn('work_area_code', $location);
            }
            if (!empty($company)) {
                    $query->whereIn('contribution_level_code', $company);
            }

            $criteria = [
                'work_area_code' => $permissionLocations,
                'group_company' => $permissionGroupCompanies,
                'contribution_level_code' => $permissionCompanies,
            ];
    
            $query->where(function ($query) use ($criteria) {
                foreach ($criteria as $key => $value) {
                    if ($value !== null && !empty($value)) {
                        $query->whereIn($key, $value);
                    }
                }
            });

            $data = $query->get();
            foreach ($data as $employee) {
                $employee->access_menu = json_decode($employee->access_menu, true);
            }
            $route = 'reports-admin.employee';
        } elseif ($report_type === 'EmployeePA') {
            $query = EmployeeAppraisal::query()->orderBy('fullname'); // Start with Employee model

            if (!empty($group_company)) {
                    $query->whereIn('group_company', $group_company)->orderBy('fullname');
            }
            if (!empty($location)) {
                    $query->whereIn('work_area_code', $location);
            }
            if (!empty($company)) {
                    $query->whereIn('contribution_level_code', $company);
            }

            $criteria = [
                'work_area_code' => $permissionLocations,
                'group_company' => $permissionGroupCompanies,
                'contribution_level_code' => $permissionCompanies,
            ];
    
            $query->where(function ($query) use ($criteria) {
                foreach ($criteria as $key => $value) {
                    if ($value !== null && !empty($value)) {
                        $query->whereIn($key, $value);
                    }
                }
            });

            // Lookup untuk modal Edit dihapus: data karyawan tidak diubah dari
            // PA (employees_pa adalah view atas employees).
            $data = $query->get();
            foreach ($data as $employee) {
                $employee->access_menu = json_decode($employee->access_menu, true);
            }
            $route = 'reports-admin.employeepa';

            $link = __('Report');

            return view($route, compact('data', 'link', 'filters'));
        } elseif ($report_type === 'Achievement') {
            
            // Baris dimuat per halaman lewat achievementData().
            $data = collect();
            $route = 'reports-admin.achievement';
        }else {
            $data = collect(); // Empty collection for unknown report types
            $route = 'reports-admin.empty';
        }

        $link = __('Report');

        return view($route, compact('data', 'link', 'filters'));
    }

    // public function generateReportExcel(Request $request)
    // {
    //     // Logika untuk generate report
        
    //     $reportType = $request->export_report_type;
    //     $groupCompany = $request->export_group_company;
    //     $company = $request->export_company;
    //     $location = $request->export_location;
    //     $period = $request->export_period;
    //     $permissionLocations = $this->permissionLocations;
    //     $permissionCompanies = $this->permissionCompanies;
    //     $permissionGroupCompanies = $this->permissionGroupCompanies;
    //     $admin = 1;

    //     $directory = 'report/excel'; // Direktori tempat file akan disimpan
    //     $date = now()->format('dmY');
    //     $reportName = 'Nama Report';
    //     $fileName = $reportType.'_'.$date.'.xlsx'; // Nama file yang akan disimpan

    //     if($reportType==='Goal'){
    //         $export = new GoalExport($period, $groupCompany, $location, $company, $admin, $permissionLocations, $permissionCompanies, $permissionGroupCompanies);
    //         $fileContent = Excel::download($export, $fileName)->getFile();
    //     }
    //     return false;

    //     // Mengecek dan membuat direktori jika belum ada
    //     if (!Storage::disk('public')->exists($directory)) {
    //         Storage::disk('public')->makeDirectory($directory, 0755, true); // Buat direktori dengan izin 0755 (opsional)
    //     }

    //     // Menyimpan file ke dalam direktori yang sudah ada
    //     Storage::disk('public')->put($directory . '/' . $fileName, $fileContent);

    //     // Simpan informasi report ke dalam database
    //     $filePath = $directory . '/' . $fileName;
    //     $report = new Report();
    //     $report->name = $reportName;
    //     $report->file_path = $filePath;
    //     $report->save();

    //     return redirect()->back()->with('success', 'Report berhasil di-generate dan disimpan.');
    // }
    
    public function generateReportExcel(Request $request)
{
    $reportType = $request->export_report_type;
    $groupCompany = $request->export_group_company ? explode(',', $request->export_group_company) : [];
    $company = $request->export_company ? explode(',', $request->export_company) : [];
    $location = $request->export_location ? explode(',', $request->export_location) : [];
    $period = $request->export_period;
    $permissionLocations = $this->permissionLocations;
    $permissionCompanies = $this->permissionCompanies;
    $permissionGroupCompanies = $this->permissionGroupCompanies;
    $admin = 1;

    $directory = 'exports';
    $date = now()->format('Ymd_His');
    $reportName = $reportType . ' Report';
    $fileName = strtolower($reportType) . '_' . $date . '.xlsx';

    if ($reportType === 'Goal') {
        $export = new \App\Exports\GoalExport($period, $groupCompany, $location, $company, $admin, $permissionLocations, $permissionCompanies, $permissionGroupCompanies);
        $fileContent = \Maatwebsite\Excel\Facades\Excel::download($export, $fileName)->getFile();
    } elseif ($reportType === 'Achievement') {
        $query = \App\Models\Goal::with([
            'employee',
            'achievement.approver'
        ])->whereHas('achievement.approver');

        $query->whereHas('employee', function ($q) use ($groupCompany, $location, $company) {
            if (!empty($groupCompany)) {
                $q->whereIn('group_company', is_array($groupCompany) ? $groupCompany : [$groupCompany]);
            }
            if (!empty($location)) {
                $q->whereIn('work_area_code', is_array($location) ? $location : [$location]);
            }
            if (!empty($company)) {
                $q->whereIn('contribution_level_code', is_array($company) ? $company : [$company]);
            }
        });

        $query->where('period', $period ?? date('Y'));
        $data = $query->get();

        $approvalLayers = \App\Models\ApprovalLayer::whereIn('employee_id', $data->pluck('employee_id')->filter()->unique())
            ->where('layer', 1)
            ->get()
            ->keyBy(function ($item) {
                return $item->employee_id . '-' . $item->approver_id;
            });

        // Bulk, sama seperti di getReportContent(): satu query untuk semua goal.
        $achievementsByGoal = KPIAchievementService::getByGoals($data->pluck('id'));

        $data->map(function($item) use ($approvalLayers, $achievementsByGoal) {
            $formData = json_decode($item->form_data, true) ?? [];
            $achievementData = $achievementsByGoal[$item->id] ?? [];
            $isEmptyAchievement = empty($achievementData);

            foreach ($formData as &$kpi) {
                $kpiId = $kpi['kpi_id'] ?? null;
                $kpi['ach'] = $kpiId && isset($achievementData[$kpiId]['ach']) ? $achievementData[$kpiId]['ach'] : array_fill(1, 12, null);
                $kpi['attachment'] = $kpiId && isset($achievementData[$kpiId]['attachment']) ? $achievementData[$kpiId]['attachment'] : array_fill(1, 12, null);
                $kpi['approval_status'] = $kpiId && isset($achievementData[$kpiId]['approval_status']) ? $achievementData[$kpiId]['approval_status'] : array_fill(1, 12, null);

                $values = KPIService::monthlyValues($kpi, $kpi['ach'], $item->period);
                $actual = $this->kpiService->aggregate($kpi['calculation_method'] ?? 'last', $values, $kpi['review_period'] ?? null);
                $achievementValue = $isEmptyAchievement ? 0 : $this->kpiService->achievement($actual, (float)($kpi['target'] ?? 0), $kpi['type'] ?? 'Higher Better');

                $reviewPeriodMap = GoalOptions::reviewPeriodLabels();
                $calculationMethodMap = GoalOptions::calculationMethodLabels();

                $kpi['actual'] = round($actual, 2);
                $kpi['achievement'] = round($achievementValue, 2);
                $kpi['review_period_label'] = $reviewPeriodMap[$kpi['review_period'] ?? ''] ?? '-';
                $kpi['calculation_method_label'] = $calculationMethodMap[KPIService::normalizeCalcMethod($kpi['calculation_method'] ?? null) ?? ''] ?? '-';
            }

            $item->formData = $formData;
            $achievement = $item->achievement;

            if ($achievement) {
                $achievement->formatted_created_at = \Carbon\Carbon::parse($achievement->created_at)->format('d M Y g:ia');
                $achievement->formatted_updated_at = \Carbon\Carbon::parse($achievement->updated_at)->format('d M Y g:ia');
                $approver = optional($achievement->approver);
                $achievement->name = $approver->fullname ? $approver->fullname . ' (' . $approver->employee_id . ')' : '-';
                $key = $item->employee_id . '-' . $achievement->current_approver_employee_id;
                $layerData = $approvalLayers->get($key);
                $achievement->approvalLayer = $layerData->layer ?? null;
                $item->achievement = $achievement;
            } else {
                $item->setRelation('achievement', (object)[
                    'name' => '-',
                    'approvalLayer' => null,
                    'formatted_created_at' => '-',
                    'formatted_updated_at' => '-',
                    'approval_status' => '-',
                ]);
            }

            return $item;
        });

        $export = new \App\Exports\AchievementExport($data);
        $fileContent = \Maatwebsite\Excel\Facades\Excel::download($export, $fileName)->getFile();
    } else {
        return redirect()->back()->with('error', 'Report type tidak valid.');
    }

    if (!\Illuminate\Support\Facades\Storage::disk('public')->exists($directory)) {
        \Illuminate\Support\Facades\Storage::disk('public')->makeDirectory($directory, 0755, true);
    }

    \Illuminate\Support\Facades\Storage::disk('public')->put($directory . '/' . $fileName, file_get_contents($fileContent));

    $filePath = $directory . '/' . $fileName;
    $report = new \App\Models\Report();
    $report->name = $reportName;
    $report->file_path = $filePath;
    $report->save();

    return redirect()->back()->with('success', 'Report berhasil di-generate dan disimpan.');
}

}
