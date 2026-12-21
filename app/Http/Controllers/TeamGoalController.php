<?php

namespace App\Http\Controllers;

use App\Exports\InvalidGoalImport;
use App\Imports\GoalsDataImportManager;
use App\Models\Appraisal;
use App\Models\Approval;
use App\Models\ApprovalLayer;
use App\Models\ApprovalRequest;
use App\Models\ApprovalSnapshots;
use App\Models\Employee;
use App\Models\Goal;
use App\Models\KPIAchievement;
use App\Models\Schedule;
use App\Models\User;
use App\Services\AppService;
use App\Services\KPIAchievementService;
use App\Services\KPIService;
use App\Support\GoalOptions;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use RealRashid\SweetAlert\Facades\Alert;
use stdClass;

class TeamGoalController extends Controller
{
    protected $category;
    protected $user;
    protected $appService;
    protected $period;
    protected $kpiService;

    public function __construct(AppService $appService, KPIService $kpiService)
    {
        $this->category = 'Goals';
        $this->appService = $appService;
        $this->user = Auth::user()->employee_id;
        $this->period = $this->appService->goalPeriod();
        $this->kpiService = $kpiService;
    }

    function index(Request $request) {
        
        $user = Auth::user()->employee_id;

        // Retrieve the selected year from the request
        $filterYear = $request->input('filterYear');
        
        $tasks = ApprovalLayer::with(['employee', 'subordinates' => function ($query) use ($user, $filterYear) {
            // 'employee' + 'manager' wajib ikut di-eager-load: keduanya dipakai
            // di map() di bawah, dan tanpa ini setiap subordinate memicu dua
            // query employees sendiri (86 query lazy-load pada satu halaman).
            $query->with(['goal', 'employee', 'manager', 'updatedBy', 'initiated', 'approval' => function ($query) {
            $query->with('approverName');
            }])->whereHas('goal', function ($query) {
            $query->whereNull('deleted_at');
            })->whereHas('approvalLayer', function ($query) use ($user) {
            $query->where('employee_id', $user)->orWhere('approver_id', $user);
            })->when($filterYear, function ($query) use ($filterYear) {
            $query->where('period', $filterYear);
            }, function ($query) {
            $query->where('period', $this->period);
            });
        }])
        ->whereHas('subordinates', function ($query) use ($user, $filterYear) {
            $query->with(['goal', 'updatedBy', 'approval' => function ($query) {
            $query->with('approverName');
            }])->whereHas('goal', function ($query) {
            $query->whereNull('deleted_at');
            })->whereHas('approvalLayer', function ($query) use ($user) {
            $query->where('employee_id', $user)->orWhere('approver_id', $user);
            })->when($filterYear, function ($query) use ($filterYear) {
            $query->where('period', $filterYear);
            }, function ($query) {
            $query->where('period', $this->period);
            });
        })
        ->where('approver_id', $user)
        ->get()
        ->groupBy('employee_id')
        ->map(function ($groupedTasks) {
            return $groupedTasks->sortByDesc('layer')->first();
        })
        ->values(); // Reset the indexing after grouping and sorting
        
        // ---- Lookup bulk -------------------------------------------------
        // Sebelumnya setiap subordinate menjalankan 5 query sendiri (layer,
        // appraisal exists, achievement per goal, achievement terakhir,
        // isFirstLayer). Untuk manager dengan 150 anak buah itu ~750 query
        // hanya untuk merender satu halaman. Sekarang semuanya diambil sekali
        // di depan.
        $allSubordinates = $tasks->pluck('subordinates')->flatten();
        $subordinateGoalIds = $allSubordinates->pluck('goal.id')->filter()->unique();
        $subordinateEmployeeIds = $allSubordinates->pluck('employee_id')->filter()->unique();

        $layerMap = ApprovalLayer::layerMapFor($subordinateEmployeeIds);

        $appraisedGoalIds = $subordinateGoalIds->isEmpty()
            ? collect()
            : Appraisal::whereIn('goals_id', $subordinateGoalIds)->pluck('goals_id')->flip();

        $achievementsByGoal = KPIAchievementService::getByGoals($subordinateGoalIds);

        $latestAchievements = $subordinateGoalIds->isEmpty()
            ? collect()
            : KPIAchievement::with('approver')
                ->whereIn('goal_id', $subordinateGoalIds)
                ->orderBy('updated_at', 'DESC')
                ->get()
                ->groupBy('goal_id')
                ->map->first();

        $firstLayerMap = $subordinateEmployeeIds->isEmpty()
            ? collect()
            : ApprovalLayer::whereIn('employee_id', $subordinateEmployeeIds)
                ->where('approver_id', $this->user)
                ->where('layer', 1)
                ->get()
                ->keyBy('employee_id');
        // ------------------------------------------------------------------

        $tasks->each(function($item) use ($layerMap, $appraisedGoalIds, $achievementsByGoal, $latestAchievements, $firstLayerMap) {
            $item->subordinates->map(function($subordinate) use ($layerMap, $appraisedGoalIds, $achievementsByGoal, $latestAchievements, $firstLayerMap) {
                // Format created_at
                $createdDate = Carbon::parse($subordinate->created_at);
                if ($createdDate->isToday()) {
                    $subordinate->formatted_created_at = 'Today ' . $createdDate->format('g:i A');
                } else {
                    $subordinate->formatted_created_at = $createdDate->format('d M Y');
                }
    
                // Format updated_at
                $updatedDate = Carbon::parse($subordinate->updated_at);
                if ($updatedDate->isToday()) {
                    $subordinate->formatted_updated_at = 'Today ' . $updatedDate->format('g:i A');
                } else {
                    $subordinate->formatted_updated_at = $updatedDate->format('d M Y');
                }
                
                // Determine name and approval layer
                if ($subordinate->employee && $subordinate->sendback_to == $subordinate->employee->employee_id) {
                    $subordinate->name = $subordinate->employee->fullname . ' (' . $subordinate->employee->employee_id . ')';
                    $subordinate->approvalLayer = '';
                } else {
                    $subordinate->name = $subordinate->manager ? $subordinate->manager->fullname . ' (' . $subordinate->manager->employee_id . ')' : '';
                    $subordinate->approvalLayer = $layerMap[$subordinate->employee_id.'-'.$subordinate->current_approval_id] ?? null;
                }

                $subordinate->appraisalCheck = $appraisedGoalIds->has($subordinate->goal->id);

                // PA yang disubmit hanya meng-"auto approve" goal yang belum disetujui atasan.
                $subordinate->isAutoApproved = $subordinate->appraisalCheck && $subordinate->status != 'Approved';

                $subordinate->canApproveGoal = $this->appService->goalScheduleOpenFor($subordinate->employee, $subordinate->goal->period);

                // Add object to array $data
                
                $formData = $this->parseGoalFormData(
                    json_decode($subordinate->goal->form_data, true),
                    $achievementsByGoal[$subordinate->goal->id] ?? [],
                    $subordinate->goal->period
                );

                $subordinate->goal->form_data_parsed = $formData;
                $subordinate->goal->hasAchievement = collect($formData)->pluck('ach')->flatten()->filter(fn($v) => $v !== null && $v !== '')->isNotEmpty();

                $subordinate->goal->achievement_status = $this->achievementStatus(
                    $latestAchievements[$subordinate->goal->id] ?? null
                );

                $subordinate->isFirstLayer = $firstLayerMap[$subordinate->employee_id] ?? null;

                return $subordinate;
            });
        });

        $notasks = ApprovalLayer::with([
            'employee',
            'employee.managerL1',
        ])
        ->where('approver_id', $user)
        ->whereHas('employee', fn($q) => $q->where('access_menu->doj', 1))
        ->whereHas('employee', fn($q) => $q->whereNull('deleted_at'))
        ->whereDoesntHave('subordinates', function ($q) use ($user, $filterYear) {
            $q->where('period', $filterYear ?? $this->period)
              ->where('category', $this->category);
        })
        ->get();  

        // Sama seperti di atas: satu query untuk semua baris, bukan satu per baris.
        $notaskEmployeeIds = $notasks->pluck('employee_id')->filter()->unique();

        $notaskFirstLayerIds = $notaskEmployeeIds->isEmpty()
            ? collect()
            : ApprovalLayer::whereIn('employee_id', $notaskEmployeeIds)
                ->where('approver_id', $user)
                ->where('layer', 1)
                ->pluck('employee_id')
                ->flip();

        $notasks = $notasks->map(function($item) use ($notaskFirstLayerIds) {
            // Format created_at
            $doj = Carbon::parse($item->employee->date_of_joining);

            $item->isManager = $notaskFirstLayerIds->has($item->employee_id);
            $item->formatted_doj = $doj->format('d M Y');
            
            return $item;
        })->values(); // Reset the indexing after mapping

        $notasks = $notasks->sortByDesc('isManager')->values(); // Reset the indexing after sorting
        
        // $data dan $formData dulu dibangun di sini dari query $datas — yang
        // isinya duplikat persis dari $tasks di atas (query yang sama, eager
        // load yang sama, dijalankan dua kali). Hasilnya tidak pernah dibaca
        // sama sekali oleh pages/goals/team-goal.blade.php, jadi query dan
        // loop-nya dihapus. Variabelnya tetap dikirim ke view sebagai nilai
        // kosong supaya compact() di bawah tidak berubah bentuk.
        $data = [];
        $formData = [];

        $noAchievements = $tasks->flatMap(fn($t) => $t->subordinates)
            ->filter(fn($s) => $s->goal->hasAchievement === false)
            ->collect();

        // ---- Search, filter status & pagination (server-side) -----------
        // Dulu semua baris dirender sekaligus lalu difilter di browser; untuk
        // approver dengan 300+ anak buah HTML-nya bisa 1–2 MB. Sekarang status
        // tiap baris dihitung di sini (aturan sama persis dengan yang dulu ada
        // di Blade), lalu search + filter + paginate, dan view hanya merender
        // satu halaman. Badge tiap tab dihitung dari hasil search.
        $search = Str::lower(trim((string) $request->input('customsearch', '')));
        $goalRows = $this->buildGoalRows($tasks, $notasks);
        $achRows = $this->buildAchievementRows($tasks, $noAchievements, $notasks);

        [$goalList, $goalCounts, $goalStatus] = $this->filterAndPaginateRows($request, $goalRows, $search, 'goal');
        [$achList, $achCounts, $achStatus] = $this->filterAndPaginateRows($request, $achRows, $search, 'ach');

        $path = base_path('resources/goal.json');

        // Check if the JSON file exists
        if (!File::exists($path)) {
            // Handle the situation where the JSON file doesn't exist
            abort(500, 'JSON file does not exist.');
        }

        // Read the contents of the JSON file
        $options = json_decode(File::get($path), true);

        $uomOption = $options['UoM'];
        $typeOption = $options['Type'];
        $reviewPeriodOption = $options['Review Period'];
        $calculationMethodOption = $options['Calculation Method'];

        $parentLink = __('Goal');
        $link = __('Task Box');

        $period = $this->period;

        // Periode goal yang jadwalnya sedang berjalan (start_date <= hari ini <= end_date).
        $activePeriod = $this->appService->goalActivePeriod();

        $selectYear = Schedule::withTrashed()
        ->where('event_type', 'goals')
        ->where('schedule_periode', '!=', $period)
        ->selectRaw('DISTINCT schedule_periode as period')
        ->orderBy('period', 'ASC')
        ->get();

        $activeMainTab = in_array($request->input('tab'), ['goal', 'ach'], true) ? $request->input('tab') : null;

        // Permission importgoals sengaja tidak membuka tombol ini; itu hanya untuk menu Imports di sidebar.
        $canImportGoals = $this->goalScheduleOpen();

        return view('pages.goals.team-goal', compact('data', 'tasks', 'notasks', 'noAchievements', 'link', 'parentLink', 'formData', 'uomOption', 'typeOption', 'reviewPeriodOption', 'calculationMethodOption', 'selectYear', 'period', 'activePeriod', 'canImportGoals', 'goalList', 'goalCounts', 'goalStatus', 'achList', 'achCounts', 'achStatus', 'activeMainTab'));

    }

    public const TASK_BOX_PER_PAGE = 20;

    public const TASK_BOX_STATUSES = ['all', 'draft', 'not-initiated', 'revision', 'pending', 'approved'];

    /**
     * Baris tab Goals: semua $tasks (sudah punya goal) lalu $notasks.
     * Aturan status = yang dulu ada di Blade ($rowStatus).
     */
    private function buildGoalRows($tasks, $notasks)
    {
        $rows = collect();

        foreach ($tasks as $task) {
            $first = $task->subordinates->first();
            $formStatus = $first?->goal?->form_status;
            $status = $first?->status;

            $rowStatus = 'approved';
            if ($formStatus == 'Draft') {
                $rowStatus = 'draft';
            } elseif ($status == 'Sendback') {
                $rowStatus = 'revision';
            } elseif ($status == 'Pending' || ($first?->isAutoApproved)) {
                $rowStatus = 'pending';
            }

            $rows->push($this->taskBoxRow('task', $task, $task->employee, $rowStatus));
        }

        foreach ($notasks as $notask) {
            $rows->push($this->taskBoxRow('notask', $notask, $notask->employee, 'not-initiated'));
        }

        return $rows;
    }

    /**
     * Baris tab Achievements: $tasks yang punya achievement (layer 1 saja),
     * lalu goal tanpa achievement (layer 1), lalu $notasks yang layer 1.
     * Aturan status = yang dulu ada di Blade ($achRowStatus).
     */
    private function buildAchievementRows($tasks, $noAchievements, $notasks)
    {
        $rows = collect();

        foreach ($tasks as $task) {
            $first = $task->subordinates->first(fn ($s) => optional($s->goal)->hasAchievement);
            if (! $first || ! $first->isFirstLayer) {
                continue;
            }

            $achievementStatus = ($first->goal->achievement_status ?? [])['approval_status'] ?? null;

            $rowStatus = 'draft';
            if ($achievementStatus == 'Approved') {
                $rowStatus = 'approved';
            } elseif ($achievementStatus == 'Pending') {
                $rowStatus = 'pending';
            } elseif ($achievementStatus == 'Rejected' || $achievementStatus == 'Sendback') {
                $rowStatus = 'revision';
            }

            $row = $this->taskBoxRow('task', $task, $task->employee, $rowStatus);
            $row->subordinate = $first;
            $rows->push($row);
        }

        foreach ($noAchievements as $subordinate) {
            if (! $subordinate->isFirstLayer) {
                continue;
            }
            $rows->push($this->taskBoxRow('noach', $subordinate, $subordinate->employee, 'not-initiated'));
        }

        foreach ($notasks as $notask) {
            if (! $notask->isManager) {
                continue;
            }
            $rows->push($this->taskBoxRow('notask', $notask, $notask->employee, 'not-initiated'));
        }

        return $rows;
    }

    private function taskBoxRow(string $type, $item, $employee, string $status): object
    {
        return (object) [
            'type' => $type,
            'item' => $item,
            'status' => $status,
            'search' => Str::lower(($employee->fullname ?? '').' '.($employee->employee_id ?? '')),
        ];
    }

    /**
     * Search (nama / employee ID) -> hitung badge per status -> filter status
     * -> paginate. Parameter query per tab: {prefix}_status, {prefix}_page.
     */
    private function filterAndPaginateRows(Request $request, $rows, string $search, string $prefix): array
    {
        if ($search !== '') {
            $rows = $rows->filter(fn ($row) => str_contains($row->search, $search))->values();
        }

        $counts = array_fill_keys(self::TASK_BOX_STATUSES, 0);
        $counts['all'] = $rows->count();
        foreach ($rows as $row) {
            $counts[$row->status]++;
        }

        $status = $request->input($prefix.'_status', 'all');
        if (! in_array($status, self::TASK_BOX_STATUSES, true)) {
            $status = 'all';
        }
        if ($status !== 'all') {
            $rows = $rows->where('status', $status)->values();
        }

        $pageName = $prefix.'_page';
        $page = max(1, (int) $request->input($pageName, 1));
        $lastPage = max(1, (int) ceil($rows->count() / self::TASK_BOX_PER_PAGE));
        $page = min($page, $lastPage);

        $paginator = new \Illuminate\Pagination\LengthAwarePaginator(
            $rows->forPage($page, self::TASK_BOX_PER_PAGE)->values(),
            $rows->count(),
            self::TASK_BOX_PER_PAGE,
            $page,
            ['path' => $request->url(), 'pageName' => $pageName]
        );
        $paginator->appends(array_merge($request->except($pageName), ['tab' => $prefix]));

        return [$paginator, $counts, $status];
    }
    
    function create($id) {

        $id = decrypt($id);

        $period = $this->appService->goalPeriod();
        $employee = Employee::where('employee_id', $id)->first();
        $access_menu = json_decode($employee->access_menu, true);
        $goal_access = $access_menu['goals'] ?? null;
        $doj_access = $access_menu['doj'] ?? null;

        if (!$goal_access || !$doj_access) {
            // User ID doesn't match the condition, show error message
            if ($this->user != $id) {
                Session::flash('error', [
                    'title' => 'Cannot create goal',
                    'message' => "This employee not granted access to initiate Goals"
                ]);
                return redirect('team-goals');
            } else {
                Session::flash('error', [
                    'title' => 'Cannot create goal',
                    'message' => "You are not granted access to initiate Goals."
                ]);
            }
            return redirect('goals');
        }

        $goal = Goal::where('employee_id', $id)->where('period', $period)->get();
        if ($goal->isNotEmpty()) {
            // User ID doesn't match the condition, show error message
            Session::flash('error', [
                'title' => 'Cannot create goal',
                'message' => "You already initiated Goals for $period."
            ]);

            return redirect('team-goals');

        }

        $datas = ApprovalLayer::with(['employee'])->where('employee_id', $id)->where('layer', 1)->get();  
        if (!$datas->first()) {
            Session::flash('error', [
                'title' => 'Cannot create goal',
                'message' => "There is no direct manager assigned in employee position!"
            ]);

            return redirect('team-goals');
        }

        $path = base_path('resources/goal.json');

        // Check if the JSON file exists
        if (!File::exists($path)) {
            // Handle the situation where the JSON file doesn't exist
            abort(500, 'JSON file does not exist.');
        }

        // Read the contents of the JSON file
        $uomOptions = json_decode(File::get($path), true);

        $uomOption = $uomOptions['UoM'];
        $typeOption = $uomOptions['Type'];
        $reviewPeriodOption = $uomOptions['Review Period'];
        $calculationMethodOption = $uomOptions['Calculation Method'];
        
        $parentLink = __('Goal');
        $link = 'Create';

        return view('pages.goals.form', compact('datas', 'link', 'parentLink', 'uomOption', 'typeOption', 'reviewPeriodOption', 'calculationMethodOption', 'period'));

    }

    function edit($id) {

        $period = $this->appService->goalPeriod();

        $goalsQuery = Goal::with(['approvalRequest' => function ($query) {
            $query->where('created_by', Auth::user()->id);
        }])->where('id', $id);
        $goal =  $goalsQuery->first();
        $goalsCheck = $goalsQuery->where('period', $period)->get();

        $parentLink = __('Goal');
        $link = __('Edit');

        $path = base_path('resources/goal.json');

        if(!$goal){
            Session::flash('error', [
                'title' => 'Cannot update goal',
                'message' => "Goal data not found."
            ]);
            return redirect()->route('team-goals');
        }else{

            if ($this->appService->managerGoalEditClosed($goal, $this->user)) {
                Session::flash('error', [
                    'title' => 'Cannot update goal',
                    'message' => "The goal schedule for period {$goal->period} is closed. You can no longer update or submit this goal.",
                ]);

                return redirect('team-goals');
            }

            if ($goalsCheck->isEmpty() || $goalsCheck->first()->approvalRequest == null) {
                // User ID doesn't match the condition, show error message
                Session::flash('error', [
                    'title' => 'Permission Denied',
                    'message' => "You do not have permission to edit this goal."
                ]);
    
                if ($this->user != $goal->employee_id) {
                    return redirect('team-goals');
                }
                return redirect('goals');
            }

            // Check if the JSON file exists
            if (!File::exists($path)) {
                // Handle the situation where the JSON file doesn't exist
                abort(500, 'JSON file does not exist.');
            }

            $approvalRequest = ApprovalRequest::with(['employee' => function($q) {
                $q->select('id', 'fullname', 'employee_id', 'designation_name', 'job_level', 'group_company', 'unit');
            }])->where('form_id', $goal->id)->first();
            // Read the contents of the JSON file
            $formData = is_array($goal->form_data) ? $goal->form_data : json_decode($goal->form_data, true);

            $formCount = count($formData);

            $options = json_decode(File::get($path), true);
            $uomOption = $options['UoM'];
            $typeOption = $options['Type'];
            $reviewPeriodOption = $options['Review Period'];
            $calculationMethodOption = $options['Calculation Method'];

            $selectedUoM = [];
            $selectedType = [];
            $weightage = [];
            $selectedReviewPeriod = [];
            $selectedCalculationMethod = [];
            $totalWeightages = 0;
            
            foreach ($formData as $index => $row) {
                $selectedUoM[$index] = $row['uom'] ?? '';
                $selectedType[$index] = $row['type'] ?? '';
                $weightage[$index] = $row['weightage'] ?? '';
                $selectedReviewPeriod[$index] = $row['review_period'] ?? '';
                $selectedCalculationMethod[$index] = $row['calculation_method'] ?? '';
                $totalWeightages += (float)$weightage[$index];
            }

            $data = is_array($goal->form_data) ? $goal->form_data : json_decode($goal->form_data, true);
            
            return view('pages.goals.edit', compact('goal', 'formCount', 'link', 'data', 'uomOption', 'selectedUoM', 'typeOption', 'reviewPeriodOption', 'calculationMethodOption', 'selectedType', 'selectedReviewPeriod', 'selectedCalculationMethod', 'approvalRequest', 'totalWeightages', 'parentLink'));
        }

    }

    function approval($id) {

        // Mengambil data pengajuan berdasarkan employee_id atau manager_id
        $datas = ApprovalRequest::with(['employee', 'goal', 'manager', 'approval' => function ($query) {
            $query->with('approverName'); // Load nested relationship
        }])->where('form_id', $id)->get();

        // Approve / sendback goal mengikuti schedule goals.
        $first = $datas->first();
        if ($first && ! $this->appService->goalScheduleOpenFor($first->employee, $first->period)) {
            Session::flash('error', [
                'title' => 'Cannot approve goal',
                'message' => "The goal schedule for period {$first->period} is closed. You can no longer approve or send back this goal.",
            ]);

            return redirect('team-goals');
        }

        $data = [];
        
        foreach ($datas as $request) {
            // Memeriksa status form dan pembuatnya
            if ($request->goal->form_status != 'Draft' || $request->created_by == Auth::user()->id) {
                // Mengambil nilai fullname dari relasi approverName
                if ($request->approval->first()) {
                    $approverName = $request->approval->first();
                    $dataApprover = $approverName->approverName->fullname;
                }else{
                    $dataApprover = '';
                }
        
                // Buat objek untuk menyimpan data request dan approver fullname
                $dataItem = new stdClass();

                $dataItem->request = $request;
                $dataItem->approver_name = $dataApprover;
              

                // Tambahkan objek $dataItem ke dalam array $data
                $data[] = $dataItem;
                
            }
        }
        
        $formData = [];
        if($datas->isNotEmpty()){
            $formData = json_decode($datas->first()->goal->form_data, true);
        }

        $path = base_path('resources/goal.json');

        // Check if the JSON file exists
        if (!File::exists($path)) {
            // Handle the situation where the JSON file doesn't exist
            abort(500, 'JSON file does not exist.');
        }

        // Read the contents of the JSON file
        $options = json_decode(File::get($path), true);

        $uomOption = $options['UoM'] ?? [];
        $typeOption = $options['Type'] ?? [];
        $reviewPeriodOption = $options['Review Period'] ?? [];
        $calculationMethodOption = $options['Calculation Method'] ?? [];

        $reviewPeriodMap = [];
        foreach ($reviewPeriodOption as $group) {
            foreach ($group as $opt) {
                $reviewPeriodMap[$opt['value']] = $opt['label'];
            }
        }

        $calculationMethodMap = [];
        foreach ($calculationMethodOption as $group) {
            foreach ($group as $opt) {
                $calculationMethodMap[$opt['value']] = $opt['label'];
            }
        }

        // Ambil snapshot
        $snapshots = ApprovalSnapshots::where('form_id', $id)
            ->where('employee_id', $this->user)
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($item) {
                return [
                    'id' => $item->id,
                    'created_at' => $item->created_at,
                    'data' => json_decode($item->form_data, true) ?? [],
                ];
            })
            ->values()
            ->toArray();

        $beforeSnapshot = $snapshots[0]['data'] ?? [];

        $fieldLabelMap = [
            'review_period' => 'Review Period',
            'calculation_method' => 'Calculation Method',
            'calc_method' => 'Calculation Method',
            'kpi' => 'KPI',
            'description' => 'Description',
            'target' => 'Target',
            'uom' => 'UoM',
            'weightage' => 'Weightage',
            'type' => 'Type',
        ];

        // GROUP PER KPI INDEX

        for ($i = 0; $i < count($snapshots); $i++) {
            $current = $snapshots[$i];
            $previous = $snapshots[$i + 1] ?? null;

            if (!$previous) continue; // skip first snapshot (no compare)

            foreach ($current['data'] as $kpiIndex => $curr) {
                $prev = $previous['data'][$kpiIndex] ?? null;

                if (!$prev) continue;

                $changes = [];

                foreach ($curr as $field => $value) {

                    $oldVal = $prev[$field] ?? null;
                    $newVal = $value;

                    // ✅ Mapping khusus Review Period
                    if ($field === 'review_period') {
                        $oldVal = $reviewPeriodMap[$oldVal] ?? $oldVal;
                        $newVal = $reviewPeriodMap[$newVal] ?? $newVal;
                    }

                    // ✅ Mapping khusus Calculation Method (support both keys)
                    if ($field === 'calculation_method' || $field === 'calc_method') {
                        $oldVal = $calculationMethodMap[$oldVal] ?? $oldVal;
                        $newVal = $calculationMethodMap[$newVal] ?? $newVal;
                    }

                    if ($oldVal != $newVal) {
                        $label = __($fieldLabelMap[$field] ?? ucwords(str_replace('_', ' ', $field)));

                        $changes[$label] = [
                            'old' => $oldVal,
                            'new' => $newVal
                        ];
                    }
                }

                // SKIP kalau tidak ada perubahan
                if (empty($changes)) continue;

            }
        }

        $parentLink = __('Goal');
        $link = 'Approval';   

        return view('pages.goals.approval', compact(
            'data',
            'link',
            'parentLink',
            'formData',
            'uomOption',
            'typeOption',
            'reviewPeriodOption',
            'calculationMethodOption',
            'reviewPeriodMap',
            'calculationMethodMap',
            'beforeSnapshot'
        ));

    }

    /**
     * Approval timeline of one goal: who submitted it, every approval step that
     * was taken (including the ones a sendback rolled back) and what the request
     * is waiting on right now. Rendered as a partial for the Task Box modal.
     */
    /**
     * Hitung nilai KPI (ach, attachment, actual, achievement) untuk satu goal.
     *
     * Dipakai bersama oleh index() dan achievementDetail() supaya angka di
     * daftar dan di dalam modal tidak bisa berbeda.
     *
     * @param  array|null  $formData         goal->form_data yang sudah di-decode
     * @param  array       $achievementData  hasil KPIAchievementService untuk goal ini
     */
    private function parseGoalFormData($formData, array $achievementData, $period = null): array
    {
        $formData = is_array($formData) ? $formData : [];

        foreach ($formData as &$kpi) {

            $kpiId = $kpi['kpi_id'] ?? null;

            // inject achievement
            $kpi['ach'] = $kpiId && isset($achievementData[$kpiId]['ach'])
                ? $achievementData[$kpiId]['ach']
                : array_fill(1, 12, null);

            $kpi['attachment'] = $kpiId && isset($achievementData[$kpiId]['attachment'])
                ? $achievementData[$kpiId]['attachment']
                : array_fill(1, 12, null);

            // ambil values; bulan review period kosong yang sudah jatuh tempo dihitung 0
            $values = KPIService::monthlyValues($kpi, $kpi['ach'], $period);

            // CALCULATE KPI
            $actual = $this->kpiService->aggregate(
                $kpi['calculation_method'] ?? 'last',
                $values, $kpi['review_period'] ?? null
            );

            $achievement = $this->kpiService->achievement(
                $actual,
                (float)($kpi['target'] ?? 0),
                $kpi['type'] ?? 'Higher Better'
            );

            // inject hasil ke KPI (SETELAH attachment sesuai request kamu)
            $kpi['values'] = $values;
            $kpi['actual'] = empty($values) ? '-' : round($actual, 2);
            $kpi['achievement'] = empty($values) ? 0 : round($achievement, 2);
        }
        unset($kpi);

        return $formData;
    }

    /**
     * Ringkasan status approval achievement terakhir untuk satu goal.
     */
    private function achievementStatus($latestApproval): ?array
    {
        if (!$latestApproval) {
            return null;
        }

        return [
            'current_approver_employee' => $latestApproval->approver
                ? $latestApproval->approver->fullname . ' (' . $latestApproval->approver->employee_id . ')'
                : null,
            'approval_status' => $latestApproval->approval_status,
            'approval_info' => $latestApproval->approval_info,
            'approval_date' => $latestApproval->updated_at,
            'created_by' => $latestApproval->created_by,
        ];
    }

    /**
     * Isi modal "Achievement Details" untuk satu goal, dimuat lewat AJAX.
     *
     * Sebelumnya blok ini di-render inline untuk SETIAP baris di halaman team
     * goals (43 modal, ~2,9 MB dari 3,75 MB HTML). Pengecekan hak akses
     * mengikuti approvalHistory() di bawah.
     */
    public function achievementDetail($id)
    {
        $approvalRequest = ApprovalRequest::with(['employee', 'goal'])
            ->where('form_id', $id)
            ->where('category', $this->category)
            ->firstOrFail();

        abort_unless($approvalRequest->goal, 404);

        // Sama seperti approval history: boleh dilihat oleh siapa pun di
        // approval layer karyawan tersebut, oleh pemilik goal, dan oleh user
        // yang membuat request-nya.
        $isApprover = ApprovalLayer::where('employee_id', $approvalRequest->employee_id)
            ->where('approver_id', $this->user)
            ->exists();

        if (!$isApprover
            && $approvalRequest->employee_id != $this->user
            && $approvalRequest->created_by != Auth::id()) {
            abort(403);
        }

        $goal = $approvalRequest->goal;

        $goal->form_data_parsed = $this->parseGoalFormData(
            json_decode($goal->form_data, true),
            KPIAchievementService::getByGoal($goal->id),
            $goal->period
        );

        $goal->achievement_status = $this->achievementStatus(
            KPIAchievement::with('approver')
                ->where('goal_id', $goal->id)
                ->latest('updated_at')
                ->first()
        );

        $options = GoalOptions::all();

        return view('pages.goals.partials.achievement-detail', [
            'firstSubordinate' => $approvalRequest,
            'formDataArr' => $goal->form_data_parsed,
            'reviewPeriodOption' => $options['Review Period'] ?? [],
            'calculationMethodOption' => $options['Calculation Method'] ?? [],
        ]);
    }

    function approvalHistory($id)
    {
        $approvalRequest = ApprovalRequest::with(['employee', 'initiated'])
            ->where('form_id', $id)
            ->where('category', $this->category)
            ->firstOrFail();

        // Visible to anyone in the employee's approval layer, to the goal owner
        // and to the user who initiated the request.
        $isApprover = ApprovalLayer::where('employee_id', $approvalRequest->employee_id)
            ->where('approver_id', $this->user)
            ->exists();

        if (!$isApprover
            && $approvalRequest->employee_id != $this->user
            && $approvalRequest->created_by != Auth::id()) {
            abort(403);
        }

        // A sendback soft-deletes the approvals it resets, so withTrashed() is
        // what makes the earlier approval rounds visible again.
        $approvals = Approval::withTrashed()
            ->where('request_id', $approvalRequest->id)
            ->orderBy('id')
            ->get();

        $layers = ApprovalLayer::where('employee_id', $approvalRequest->employee_id)
            ->pluck('layer', 'approver_id');

        $employeeIds = $approvals->pluck('approver_id')
            ->push($approvalRequest->current_approval_id)
            ->push($approvalRequest->sendback_to)
            ->push($approvalRequest->employee_id)
            ->filter()->unique()->values();

        $employees = Employee::whereIn('employee_id', $employeeIds)->get()->keyBy('employee_id');

        // Approvers who already left keep their user record even when the
        // employee row is gone, so fall back to it before showing a bare id.
        $userNames = User::whereIn('employee_id', $employeeIds)->pluck('name', 'employee_id');

        $fullnameOf = fn ($employeeId) => $employees->get($employeeId)->fullname ?? $userNames[$employeeId] ?? null;

        $nameOf = function ($employeeId) use ($fullnameOf) {
            if (!$employeeId) {
                return '-';
            }
            $fullname = $fullnameOf($employeeId);

            return $fullname ? $fullname.' ('.$employeeId.')' : $employeeId;
        };

        $employeeName = $fullnameOf($approvalRequest->employee_id) ?? '-';

        $roleOf = function ($employeeId) use ($layers, $approvalRequest) {
            if (!$employeeId) {
                return null;
            }
            if ($employeeId == $approvalRequest->employee_id) {
                return __('Employee');
            }

            return isset($layers[$employeeId]) ? 'Manager L'.$layers[$employeeId] : __('Approver');
        };

        $events = [];

        $initiatorId = $approvalRequest->initiated->employee_id ?? $approvalRequest->employee_id;
        $events[] = [
            'type' => 'submitted',
            'title' => __('Goal submitted'),
            'actor' => $nameOf($initiatorId),
            'role' => $roleOf($initiatorId),
            'date' => $approvalRequest->created_at,
            'messages' => null,
        ];

        foreach ($approvals as $approval) {
            $events[] = [
                'type' => $approval->trashed() ? 'reset' : 'approved',
                'title' => $approval->trashed() ? __('Approved (reset by sendback)') : __('Approved'),
                'actor' => $nameOf($approval->approver_id),
                'role' => $roleOf($approval->approver_id),
                'date' => $approval->updated_at ?? $approval->created_at,
                'messages' => ApprovalRequest::approverMessage($approval->messages),
            ];
        }

        // Every approval reset by the same sendback shares one deleted_at, so
        // group them into a single sendback entry.
        $approvals->filter(fn ($approval) => $approval->trashed())
            ->groupBy(fn ($approval) => $approval->deleted_at->format('Y-m-d H:i:s'))
            ->each(function ($group) use (&$events, $nameOf) {
                $resetNames = $group->map(fn ($approval) => $nameOf($approval->approver_id))->implode(', ');

                $events[] = [
                    'type' => 'sendback',
                    'title' => __('Sent back for revision'),
                    'actor' => null,
                    'role' => null,
                    'date' => $group->first()->deleted_at,
                    'messages' => __('Approval reset for').': '.$resetNames,
                ];
            });

        if ($approvalRequest->status === 'Pending') {
            $events[] = [
                'type' => 'pending',
                'title' => __('Waiting for approval'),
                'actor' => $nameOf($approvalRequest->current_approval_id),
                'role' => $roleOf($approvalRequest->current_approval_id),
                'date' => null,
                'messages' => null,
            ];
        } elseif ($approvalRequest->status === 'Sendback') {
            $events[] = [
                'type' => 'sendback-current',
                'title' => __('Waiting for revision'),
                'actor' => $nameOf($approvalRequest->sendback_to),
                'role' => $roleOf($approvalRequest->sendback_to),
                'date' => $approvalRequest->updated_at,
                'messages' => $approvalRequest->sendback_messages,
            ];
        } elseif ($approvalRequest->status === 'Approved') {
            $events[] = [
                'type' => 'final',
                'title' => __('Fully approved'),
                'actor' => null,
                'role' => null,
                'date' => $approvalRequest->updated_at,
                'messages' => null,
            ];
        }

        // Undated entries (the step still being waited on) stay at the bottom.
        usort($events, function ($a, $b) {
            if (!$a['date']) {
                return 1;
            }
            if (!$b['date']) {
                return -1;
            }

            return $a['date'] <=> $b['date'];
        });

        // Goals are auto-approved once the PA form is submitted, which leaves the
        // request Pending without any further approval step.
        $autoApproved = Appraisal::where('goals_id', $approvalRequest->form_id)->exists();

        return view('pages.goals.partials.approval-history', compact(
            'approvalRequest',
            'employeeName',
            'events',
            'autoApproved'
        ));
    }

    public function getTooltipContent(Request $request)
    {
        $approvalRequest = ApprovalRequest::with(['manager', 'employee'])->where('employee_id', $request->id)->where('category', $this->category)->first();

        if($approvalRequest){
            if ($approvalRequest->sendback_to == $approvalRequest->employee->employee_id) {
                $name = $approvalRequest->employee->fullname.' ('.$approvalRequest->employee->employee_id.')';
                $approvalLayer = '';
            }else{
                $name = $approvalRequest->manager->fullname.' ('.$approvalRequest->manager->employee_id.')';
                $approvalLayer = ApprovalLayer::where('employee_id', $approvalRequest->employee_id)->where('approver_id', $approvalRequest->current_approval_id)->value('layer');
            }
        }
        return response()->json(['name' => $name, 'layer' => $approvalLayer]);

    }

    public function unitOfMeasurement()
    {
        $uom = file_get_contents(base_path('resources/goal.json'));
        return response()->json(json_decode($uom, true));
    }

    /** Schedule goals untuk periode berjalan sedang dibuka hari ini. */
    private function goalScheduleOpen(): bool
    {
        $activePeriod = $this->appService->goalActivePeriod();

        return $activePeriod && $activePeriod == $this->period;
    }

    public function import(Request $request)
    {
        // Import goals atasan mengikuti schedule goals, sama seperti Initiate / Revise di form.
        // Berlaku untuk semua user: permission importgoals hanya membuka import lewat menu sidebar.
        if (! $this->goalScheduleOpen()) {
            return back()->with('error', "The goal schedule for period {$this->period} is closed. You can no longer import goals.");
        }

        // Validasi file
        $request->validate([
            'file' => 'required|file|mimes:xlsx,csv,xls',
        ]);

        // Pastikan file terupload
        if ($request->hasFile('file')) {
            $filePath = $request->file('file')->store($path='public/uploads');
            Log::info("File uploaded successfully: " . $filePath);
        } else {
            Log::error("File upload failed."); 
            return back()->with('error', "File upload failed.");
        }
        DB::enableQueryLog();
        // Jalankan proses impor
        try {
            
            $import = new GoalsDataImportManager($filePath, $this->user, $this->period);
            Excel::import($import, $filePath);
            
            // Simpan data ke database setelah semua baris diproses
            $import->saveToDatabase();
            
            // Simpan transaksi
            $import->saveTransaction();
            
            $invalidEmployees = $import->getInvalidEmployees();
            // dd($invalidEmployees);
            
            $message = 'Data imported successfully.';

            if (!empty($invalidEmployees)) {
                session()->put('invalid_employees', $invalidEmployees);
                $message = 'Some of import data failed! <a href="' . route('export.invalid.goal') . '"><u>Click here to download the list of errors.</u></a>';
                return redirect()->back()->with('error', $message);
            }
            return redirect()->back()->with('success', $message);
            Log::info(Auth::id() ." Goal import : Data imported successfully.");
            
        } catch (ValidationException $e) {
            // Ambil pesan error validasi pertama yang muncul, tanpa mempedulikan nama key/kolomnya
            $firstErrorMessage = collect($e->errors())->flatten()->first();
            return redirect()->back()->with('error', $firstErrorMessage);
        } catch (\Exception $e) {
            $errorMessage = "Import failed: " . $e->getMessage(); // Define a variable
            Log::error(Auth::id() . " " . $errorMessage);
            return back()->with('error', $errorMessage);
        }
        $queries = DB::getQueryLog();
        Log::info(Auth::id() ." Executed queries import goals manager: ", $queries);
        // Redirect dengan pesan sukses
        return redirect()->back()->with('success', 'Goals imported successfully!');
    }

    public function exportInvalidGoal()
    {
        // Retrieve the invalid employees from the session or another source
        $invalidEmployees = session('invalid_employees');

        if (empty($invalidEmployees)) {
            return redirect()->back()->with('success', 'No invalid employees to export.');
        }

        // Export the invalid employees to an Excel file
        return Excel::download(new InvalidGoalImport($invalidEmployees), 'errors_goal_import.xlsx');
    }

}
