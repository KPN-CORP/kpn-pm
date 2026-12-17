<?php

namespace App\Http\Controllers;

use App\Models\Appraisal;
use App\Models\Approval;
use App\Models\ApprovalLayer;
use App\Models\ApprovalRequest;
use App\Models\ApprovalSnapshots;
use App\Models\Employee;
use App\Models\Goal;
use App\Models\KPIAchievement;
use App\Models\KPIAchievementSnapshot;
use App\Services\AppService;
use App\Services\KPIAchievementService;
use App\Services\KPIService;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use stdClass;

class MyGoalController extends Controller
{
    protected $category;
    protected $user;
    protected $appService;
    protected $path;
    protected $kpiService;


    public function __construct(AppService $appService, KPIService $kpiService)
    {
            $this->category = 'Goals';
            $this->appService = $appService;
            $this->user = Auth::user()->employee_id;
            $this->path = base_path('resources/goal.json');
            $this->kpiService = $kpiService;
    }

    function formatDate($date)
    {
        // Parse the date using Carbon
        $carbonDate = Carbon::parse($date);

        // Check if the date is today
        if ($carbonDate->isToday()) {
            return 'Today ' . $carbonDate->format('ga');
        } else {
            return $carbonDate->format('d M ga');
        }
    }

    function index(Request $request) {
        $user = $this->user;

        $period = $this->appService->goalPeriod();

        // Periode goal yang jadwalnya sedang berjalan (start_date <= hari ini <= end_date).
        // Null kalau tidak ada schedule 'goals' yang aktif hari ini.
        $activePeriod = $this->appService->goalActivePeriod();

        // Retrieve the selected year from the request
        $filterYear = $request->input('filterYear');

        // Retrieve approval requests
        $datasQuery = ApprovalRequest::with([
            'employee', 'goal', 'updatedBy', 'adjustedBy', 'initiated', 'manager',
            'approval' => function ($query) {
                $query->with('approverName'); // Load nested relationship
            }
        ])
        ->has('goal') // <--- TAMBAHKAN BARIS INI
        ->whereHas('approvalLayer', function ($query) use ($user) {
            $query->where('employee_id', $user)->orWhere('approver_id', $user);
        })
        ->where('employee_id', $user)->where('category', $this->category)->orderBy('created_at', 'DESC');

        // Apply additional filtering based on the selected year
        if (!empty($filterYear)) {
            $datasQuery->where('period', $filterYear);
        }

        $datas = $datasQuery->get();

        // ---- Lookup bulk -------------------------------------------------
        // Dulu tiga query per baris (appraisal exists, layer, achievement
        // terakhir) plus satu getByGoal lagi di loop berikutnya. Sekarang
        // masing-masing satu query untuk seluruh halaman.
        $formIds = $datas->pluck('form_id')->filter()->unique();

        $appraisedGoalIds = $formIds->isEmpty()
            ? collect()
            : Appraisal::whereIn('goals_id', $formIds)->pluck('goals_id')->flip();

        $layerMap = ApprovalLayer::layerMapFor($datas->pluck('employee_id'));

        $latestAchievements = $formIds->isEmpty()
            ? collect()
            : KPIAchievement::with('approver')
                ->whereIn('goal_id', $formIds)
                ->orderBy('updated_at', 'DESC')
                ->get()
                ->groupBy('goal_id')
                ->map->first();

        $achievementsByGoal = KPIAchievementService::getByGoals($formIds);
        // ------------------------------------------------------------------

        $formattedData = $datas->map(function($item) use ($appraisedGoalIds, $layerMap, $latestAchievements) {

            $item->appraisalCheck = $appraisedGoalIds->has($item->form_id);

            // PA yang disubmit hanya meng-"auto approve" goal yang belum disetujui atasan.
            $item->isAutoApproved = $item->appraisalCheck && $item->status != 'Approved';

            // Format created_at
            $createdDate = Carbon::parse($item->created_at);
            if ($createdDate->isToday()) {
                $item->formatted_created_at = 'Today ' . $createdDate->format('g:i A');
            } else {
                $item->formatted_created_at = $createdDate->format('d M Y');
            }

            // Format updated_at
            $updatedDate = !$item->updated_by ? Carbon::parse($item->goal->updated_at) : Carbon::parse($item->updated_at);
            // dd($updatedDate);
            if ($updatedDate->isToday()) {
                $item->formatted_updated_at = 'Today ' . $updatedDate->format('g:i A');
            } else {
                $item->formatted_updated_at = $updatedDate->format('d M Y');
            }

            // Determine name and approval layer
            if ($item->employee && $item->sendback_to == $item->employee->employee_id) {
                $item->name = $item->employee->fullname . ' (' . $item->employee->employee_id . ')';
                $item->approvalLayer = '';
            } else {
                $item->name = $item->manager ? $item->manager->fullname . ' (' . $item->manager->employee_id . ')' : '';
                $item->approvalLayer = $layerMap[$item->employee_id.'-'.$item->current_approval_id] ?? null;
            }

            $latestApproval = $latestAchievements[$item->form_id] ?? null;

            if ($latestApproval) {
                $item->achievement_status = [
                    'current_approver_employee' => $latestApproval->approver
                        ? $latestApproval->approver->fullname . ' (' . $latestApproval->approver->employee_id . ')'
                        : null,
                    'approval_status' => $latestApproval->approval_status,
                    'approval_info' => $latestApproval->approval_info,
                    'approval_date' => $latestApproval->updated_at,
                    'created_by' => $latestApproval->created_by,
                ];
            } else {
                $item->achievement_status = null;
            }

            return $item;
        });

        if (!empty($datas->first()->updatedBy)) {
            $adjustByManager = ApprovalLayer::where('approver_id', $datas->first()->updatedBy->employee_id)
                                            ->where('employee_id', $datas->first()->employee_id)
                                            ->first();
        } else {
            $adjustByManager = null;
        }

        $data = [];

        foreach ($formattedData as $request) {

            $formData = is_array($request->goal->form_data) ? $request->goal->form_data : json_decode($request->goal->form_data, true);

            $dataApprover = '';
            if ($request->approval->first()) {
                $approverName = $request->approval->first();
                $dataApprover = $approverName->approverName->fullname;
            }

            // ambil achievement (harus sudah group by kpi_id)
            $achievementData = $achievementsByGoal[$request->form_id] ?? [];
            $isEmptyAchievement = empty($achievementData);

            // dd($formData);

            // inject ke tiap KPI (pakai kpi_id, bukan index)
            foreach ($formData as $i => &$kpi) {

                $kpiId = $kpi['kpi_id'] ?? null;

                $kpi['ach'] = $kpiId && isset($achievementData[$kpiId]['ach'])
                    ? $achievementData[$kpiId]['ach']
                    : array_fill(1, 12, null);

                $kpi['attachment'] = $kpiId && isset($achievementData[$kpiId]['attachment'])
                    ? $achievementData[$kpiId]['attachment']
                    : array_fill(1, 12, null);

                $kpi['approval_status'] = $kpiId && isset($achievementData[$kpiId]['approval_status'])
                    ? $achievementData[$kpiId]['approval_status']
                    : array_fill(1, 12, null);

                $values = collect($kpi['ach'])
                    ->filter(fn($v) => $v !== null && $v !== '')
                    ->values()
                    ->toArray();

                $actual = $this->kpiService->aggregate(
                    $kpi['calculation_method'] ?? 'last',
                    $values, $kpi['review_period'] ?? null
                );
                
                $achievement = $isEmptyAchievement
                ? 0
                : $this->kpiService->achievement(
                    $actual,
                    (float)($kpi['target'] ?? 0),
                    $kpi['type'] ?? 'Higher Better'
                );
  
                $kpi['actual'] = empty($values) ? '-' : round($actual, 2);
                $kpi['achievement'] = empty($values) ? 0 : round($achievement, 2);
            }

            $dataItem = new stdClass();
            $dataItem->request = $request;
            $dataItem->approver_name = $dataApprover;
            $dataItem->formData = $formData;
            $dataItem->name = $request->name;
            $dataItem->approvalLayer = $request->approvalLayer;

            $data[] = $dataItem;
        }

        // Check if the JSON file exists
        if (!File::exists($this->path)) {
            abort(500, 'JSON file does not exist.');
        }

        // Read the contents of the JSON file
        $options = json_decode(File::get($this->path), true);

        $uomOption = $options['UoM'];
        $typeOption = $options['Type'];
        $reviewPeriodOption = $options['Review Period'];
        $calculationMethodOption = $options['Calculation Method'];

        $parentLink = __('Goal');
        $link = __('My Goal');

        $employee = Employee::where('employee_id', $user)->first();
        // No employee record (exited / not yet synced) means no goal access.
        $access_menu = json_decode($employee->access_menu ?? '{}', true);
        $access = ($access_menu['goals'] ?? false) && ($access_menu['doj'] ?? false);

        $selectYear = ApprovalRequest::where('employee_id', $user)
        ->where('category', $this->category)
        ->select('period')
        ->distinct()
        ->get()
        ->map(function ($req) {
            $req->year = (int) $req->period;
            return $req;
        });

        $countDraft = Goal::where('employee_id', $user)->where('category', $this->category)->where('form_status', 'Draft')->count();

        return view('pages.goals.my-goal', compact('data', 'link', 'parentLink', 'uomOption', 'typeOption', 'reviewPeriodOption', 'calculationMethodOption', 'access', 'selectYear', 'adjustByManager', 'period', 'activePeriod', 'countDraft'));
    }

    function show($id) {
        $data = Goal::find($id);

        return view('pages.goals.modal', compact('data')); //modal body hilang ketika modal show bentrok dengan view goal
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
                    'message' => "This employee not granted access to initiate Goals for $period."
                ]);
                return redirect('team-goals');
            } else {
                Session::flash('error', [
                    'title' => 'Cannot create goal',
                    'message' => "You are not granted access to initiate Goals for $period."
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

            if ($this->user != $id) {
                return redirect('team-goals');
            }
            return redirect('goals');
        }

        $datas = ApprovalLayer::with(['employee'])->where('employee_id', $id)->where('layer', 1)->get();
        if (!$datas->first()) {
            Session::flash('error', [
                'title' => 'Cannot create goal',
                'message' => "There is no direct manager assigned in your position!"
            ]);

            if ($this->user != $id) {
                return redirect('team-goals');
            }
            return redirect('goals');
        }

        // Check if the JSON file exists
        if (!File::exists($this->path)) {
            // Handle the situation where the JSON file doesn't exist
            abort(500, 'JSON file does not exist.');
        }

        // Read the contents of the JSON file
        $uomOptions = json_decode(File::get($this->path), true);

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

        if(!$goal){
            Session::flash('error', [
                'title' => 'Cannot update goal',
                'message' => "Goal data not found."
            ]);
            return redirect()->route('goals');
        }else{

            if ($this->appService->managerGoalEditClosed($goal, $this->user)) {
                Session::flash('error', [
                    'title' => 'Cannot update goal',
                    'message' => "The goal schedule for period {$goal->period} is closed. You can no longer update or submit this goal.",
                ]);

                return redirect('team-goals');
            }

            // Permission for the goal's initiator (creator of the approval request).
            $isCurrentPeriod = !$goalsCheck->isEmpty();
            $hasCreatorPermission = $isCurrentPeriod && $goalsCheck->first()->approvalRequest != null;

            // Pemilik goal boleh merevisi goal-nya sendiri walaupun goal tersebut
            // dibuatkan (on-behalf) oleh manager -- pasangan dari $isGoalOwner di
            // halaman My Goal. Aturan lama yang hanya mengizinkan inisiator masih
            // tersimpan di $hasCreatorPermission di atas kalau nanti dipakai lagi.
            $isGoalOwner = $isCurrentPeriod && $goal->employee_id == $this->user;

            // A rehired employee gets a NEW employee_id; the OLD one is soft-deleted on exit.
            // Goals that belong to an old/inactive employee_id are never revisable.
            $goalOwner = Employee::where('employee_id', $goal->employee_id)->first();
            $goalOwnerActive = $goalOwner && is_null($goalOwner->deleted_at);

            // Allow the direct manager to revise a team member's already-submitted goal
            // (current period) when that member's job level is 2A–3x, even though the
            // employee initiated and submitted it themselves. Only the CURRENT approver
            // of the goal (current_approval_id) may do so.
            $approvalRequest = ApprovalRequest::where('form_id', $goal->id)->first();
            $isCurrentApprover = $approvalRequest && $approvalRequest->current_approval_id == $this->user;

            $managerCanRevise = $isCurrentPeriod
                && $goalOwnerActive
                && $goalOwner->job_level >= '2A'
                && $goalOwner->job_level < '4A'
                && $isCurrentApprover;

            // Revise (goal sudah Submitted / Approved) hanya boleh selama jadwal goal
            // periode tersebut masih berjalan. Draft dan goal yang di-sendback tidak
            // terikat window ini karena belum pernah masuk proses approval.
            $activePeriod = $this->appService->goalActivePeriod();
            $scheduleOpen = $activePeriod && $activePeriod == $goal->period;
            $isReviseCase = $goal->form_status != 'Draft'
                && ($approvalRequest->status ?? null) != 'Sendback';

            if ($isReviseCase && !$scheduleOpen) {
                Session::flash('error', [
                    'title' => 'Cannot revise goal',
                    'message' => "The goal schedule for period {$goal->period} is closed. You can no longer revise this goal."
                ]);

                if ($this->user != $goal->employee_id) {
                    return redirect('team-goals');
                }
                return redirect('goals');
            }

            // ATURAN LAMA -- tanpa $isGoalOwner, goal on-behalf hanya bisa direvisi
            // oleh manager yang menginisiasinya. Sengaja tidak dihapus.
            // if (!$goalOwnerActive || (!$hasCreatorPermission && !$managerCanRevise)) {
            if (!$goalOwnerActive || (!$hasCreatorPermission && !$isGoalOwner && !$managerCanRevise)) {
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
            if (!File::exists($this->path)) {
                // Handle the situation where the JSON file doesn't exist
                abort(500, 'JSON file does not exist.');
            }

            $approvalRequest = ApprovalRequest::with(['employee' => function($q) {
                $q->select('id', 'fullname', 'employee_id', 'designation_name', 'job_level', 'group_company', 'unit');
            }])->where('form_id', $goal->id)->first();

            // Read the contents of the JSON file
            $formData = is_array($goal->form_data) ? $goal->form_data : json_decode($goal->form_data, true);

            $formCount = count($formData);

            $options = json_decode(File::get($this->path), true);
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

    public function store(Request $request)
    {
        $user = $this->user;
        $period = $this->appService->goalPeriod();
        $employee = Employee::where('employee_id', $request->employee_id)->first();
        $access_menu = json_decode($employee->access_menu, true);
        $goal_access = $access_menu['goals'] ?? null;
        $doj_access = $access_menu['doj'] ?? null;

        if (!$goal_access || !$doj_access) {
            // User ID doesn't match the condition, show error message
            if ($this->user != $request->employee_id) {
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

        // Check approval layer existence early
        $layer = ApprovalLayer::select('approver_id')
            ->where('employee_id', $request->employee_id)
            ->where('layer', 1)
            ->first();

        if (!$layer) {
            return redirect('goals')->withErrors(['error' => 'Approval layer configuration missing for this employee']);
        }

        // Handle draft vs submitted logic
        $submit_status = $request->submit_type === 'save_draft' ? 'Draft' : 'Submitted';

        // Validation for submitted forms
        if ($submit_status === 'Submitted') {
            $rules = [
                'kpi.*' => 'required|string',
                'target.*' => 'required|string',
                'uom.*' => 'required|string',
                'weightage.*' => 'required|numeric|min:5|max:100',
                'type.*' => 'required|string',
                'review_period.*' => 'required|string',
                'calculation_method.*' => 'required|string',
            ];

            $validator = Validator::make($request->all(), $rules, [
                'weightage.*.numeric' => 'Weightage must be a whole (8) or decimal (8.5) number',
                'weightage.*.min' => 'Weightage must be at least :min%',
                'weightage.*.max' => 'Weightage cannot exceed :max%',
            ]);

            if ($validator->fails()) {
                return back()->withErrors($validator)->withInput();
            }
        }

        // Check for existing goals
        $existingGoal = Goal::where('employee_id', $request->employee_id)
            ->where('category', $request->category)
            ->where('period', $period)
            ->exists();

        if ($existingGoal) {
            return redirect('goals')->withErrors(['error' => "You already have goals initiated for {$period}"]);
        }

        // Start transaction
        DB::beginTransaction();
        try {

            $nextLayer = ApprovalLayer::where('approver_id', $layer->approver_id)
                                    ->where('employee_id', $request->employee_id)->max('layer');

            // Cari approver_id pada layer selanjutnya
            $nextApprover = ApprovalLayer::where('layer', $nextLayer + 1)->where('employee_id', $request->employee_id)->value('approver_id');

            if($request->employee_id == $user) {
                $approver = $layer->approver_id;
                $statusRequest = 'Pending';
                $statusForm = $submit_status;
            } else if (!$nextApprover) {
                $approver = $layer->approver_id;
                $statusRequest = 'Approved';
                $statusForm = 'Approved';
            }else{
                $approver = $nextApprover;
                $statusRequest = 'Pending';
                $statusForm = $submit_status;
            }

            // Prepare KPI data
            $kpiData = [];
            foreach ($request->input('kpi', []) as $index => $kpi) {
                $kpiData[$index] = [
                    'kpi' => $kpi,
                    'description' => $request->description[$index] ?? '',
                    'target' => $this->appService->normalizeTarget(
                        $request->target[$index] ?? null
                    ),
                    'uom' => $request->uom[$index],
                    'weightage' => $request->weightage[$index],
                    'type' => $request->type[$index],
                    'custom_uom' => $request->custom_uom[$index] ?? null,
                    'review_period' => $request->review_period[$index] ?? null,
                    'calculation_method' => $request->calculation_method[$index] ?? null,
                    'kpi_id' => Str::uuid(),
                ];
            }

            // Save main goal record
            $goal = new Goal();
            $goal->id = Str::uuid();
            $goal->employee_id = $request->employee_id;
            $goal->category = $request->category;
            $goal->form_data = json_encode($kpiData);
            $goal->form_status = $statusForm;
            $goal->period = $period;

            if (!$goal->save()) {
                throw new Exception("Failed to save goal data");
            }

            // Save approval snapshot
            $snapshot = new ApprovalSnapshots();
            $snapshot->id = Str::uuid();
            $snapshot->form_id = $goal->id;
            $snapshot->form_data = $goal->form_data;
            $snapshot->employee_id = $request->employee_id;
            $snapshot->created_by = Auth::id();

            if (!$snapshot->save()) {
                throw new Exception("Failed to save approval snapshot");
            }

            // Create approval request
            $approvalRequest = new ApprovalRequest();
            $approvalRequest->form_id = $goal->id;
            $approvalRequest->category = $this->category;
            $approvalRequest->employee_id = $request->employee_id;
            $approvalRequest->current_approval_id = $approver; /// Approver pertama
            $approvalRequest->period = $period;
            $approvalRequest->status = $statusRequest;
            $approvalRequest->created_by = Auth::id();

            if (!$approvalRequest->save()) {
                throw new Exception("Failed to create approval request");
            }

            // Create initial approval record
            if($request->employee_id != Auth::user()->employee_id){
                $approval = new Approval();
                $approval->request_id = $approvalRequest->id;
                $approval->approver_id = Auth::user()->employee_id;
                $approval->created_by = Auth::id();
                $approval->status = 'Approved';

                if (!$approval->save()) {
                    throw new Exception("Failed to record approval");
                }
            }

            DB::commit();

            return $user != $request->employee_id
                ? redirect('team-goals')->with('success', 'Goal saved successfully')
                : redirect('goals')->with('success', 'Goal saved successfully');

        } catch (Exception $e) {
            DB::rollBack();
            Log::error('Goal store failed: ' . $e->getMessage(), [
                'user' => Auth::id(),
                'employee_id' => $request->employee_id,
                'trace' => $e->getTraceAsString()
            ]);

            return back()
                ->withInput()
                ->withErrors(['error' => 'Failed to save goal: ' . $e->getMessage()]);
        }
    }

    public function update(Request $request)
    {
        $user = $this->user;
        $period = $this->appService->goalPeriod();

        // Dicek dari pemilik goal di database, bukan dari employee_id yang dikirim form.
        $targetGoal = Goal::findOrFail($request->id);
        if ($this->appService->managerGoalEditClosed($targetGoal, $user)) {
            Session::flash('error', [
                'title' => 'Cannot update goal',
                'message' => "The goal schedule for period {$targetGoal->period} is closed. You can no longer update or submit this goal.",
            ]);

            return redirect('team-goals');
        }

        // Validate submission type
        $submit_status = $request->submit_type === 'save_draft' ? 'Draft' : 'Submitted';

        // Validation for submitted forms
        if ($submit_status === 'Submitted') {
            $rules = [
                'kpi.*' => 'required|string',
                'target.*' => 'required|numeric',
                'uom.*' => 'required|string',
                'weightage.*' => 'required|numeric|min:5|max:100',
                'type.*' => 'required|string',
                'review_period.*' => 'required|string',
                'calculation_method.*' => 'required|string',
            ];

            $validator = Validator::make($request->all(), $rules, [
                'weightage.*.numeric' => 'Weightage must be a whole (8) or decimal (8.5) number',
                'weightage.*.min' => 'Weightage must be at least :min%',
                'weightage.*.max' => 'Weightage cannot exceed :max%',
            ]);

            if ($validator->fails()) {
                return back()->withErrors($validator)->withInput();
            }
        }

        $statusRequest = 'Pending';

        $approver = null;

        $firstLayer = ApprovalLayer::where('employee_id', $request->employee_id)->orderBy('layer', 'asc')->first();
        $approver = $firstLayer->approver_id;

        $existingGoal = Goal::select('id', 'form_status', 'period')->find($request->id);
        $existingStatus = ApprovalRequest::where('form_id', $request->id)->value('status');

        // Goal yang sudah Approved lalu direvisi harus mengulang proses approval dari
        // layer 1, siapapun yang merevisi. Tanpa ini, revisi oleh approver layer terakhir
        // akan langsung Approved lagi tanpa persetujuan ulang.
        $wasApproved = $existingGoal && $existingGoal->form_status === 'Approved';

        // Guard yang sama dengan edit(): revisi hanya boleh selama jadwal goal periode
        // tersebut masih berjalan, supaya POST langsung tidak menembus window schedule.
        $activePeriod = $this->appService->goalActivePeriod();
        $scheduleOpen = $existingGoal && $activePeriod && $activePeriod == $existingGoal->period;
        $isReviseCase = $existingGoal
            && $existingGoal->form_status != 'Draft'
            && $existingStatus != 'Sendback';

        if ($isReviseCase && !$scheduleOpen) {
            Session::flash('error', [
                'title' => 'Cannot revise goal',
                'message' => "The goal schedule for period {$existingGoal->period} is closed. You can no longer revise this goal."
            ]);

            return $request->employee_id != $user
                ? redirect('team-goals')
                : redirect('goals');
        }

        if($request->employee_id != $user && !$wasApproved){
            $nextLayer = ApprovalLayer::where('approver_id', $user)
                                        ->where('employee_id', $request->employee_id)->max('layer');

            // Cari approver_id pada layer selanjutnya
            $nextApprover = ApprovalLayer::where('layer', $nextLayer + 1)->where('employee_id', $request->employee_id)->value('approver_id');

            if (!$nextApprover) {
                $approver = $user;
                $statusRequest = 'Approved';
                $submit_status = 'Approved';
            }else{
                $approver = $nextApprover;
                $statusRequest = $statusRequest;
                $submit_status = 'Submitted';
            }
        }

        // Start transaction
        DB::beginTransaction();
        try {
            // Get existing goal
            $goal = Goal::findOrFail($request->id);

            $oldReviewPeriod = $goal->review_period;

            // Check ownership
            if ($goal->employee_id != $request->employee_id) {
                throw new Exception("You don't have permission to update this goal");
            }

            // Prepare KPI data
            $kpiData = [];
            $oldKpis = collect(is_array($goal->form_data) ? $goal->form_data : json_decode($goal->form_data, true) ?? [])
                ->filter(fn ($item) => !empty($item['kpi_id']))
                ->keyBy('kpi_id');

            foreach ($request->input('kpi', []) as $index => $kpi) {

                $kpiId = $request->kpi_id[$index] ?? Str::uuid();

                $newReviewPeriod = $request->review_period[$index] ?? null;

                $kpiId = (string) $kpiId;

                $oldReviewPeriod = data_get(
                    $oldKpis->get($kpiId),
                    'review_period'
                );

                /**
                 * Delete achievement jika review period berubah
                 */
                if (
                    !empty($request->kpi_id[$index]) &&
                    $oldReviewPeriod != $newReviewPeriod
                ) {

                    $this->deleteAchievementForChangedReviewPeriod(
                        $goal->id,
                        $kpiId
                    );
                }

                $kpiData[$index] = [
                    'kpi' => $kpi,
                    'description' => $request->description[$index] ?? '',
                    'target' => $this->appService->normalizeTarget(
                        $request->target[$index] ?? null
                    ),
                    'uom' => $request->uom[$index],
                    'weightage' => $request->weightage[$index],
                    'type' => $request->type[$index],
                    'custom_uom' => $request->custom_uom[$index] ?? null,
                    'review_period' => $newReviewPeriod,
                    'calculation_method' => $request->calculation_method[$index] ?? null,
                    'kpi_id' => $kpiId,
                ];
            }

            // cek perubahan KPI
            $oldFormData = json_decode(
                $goal->form_data,
                true
            ) ?? [];

            $hasGoalChanged = false;

            foreach ($kpiData as $index => $newKpi) {

                $oldKpi =
                    $oldFormData[$index]
                    ?? [];

                // ignore kpi_id
                unset(
                    $oldKpi['kpi_id'],
                    $newKpi['kpi_id']
                );

                if (
                    json_encode($oldKpi)
                    !==
                    json_encode($newKpi)
                ) {

                    $hasGoalChanged = true;

                    break;
                }
            }

            // reset achievement approval
            if ($hasGoalChanged) {

                KPIAchievement::where(
                    'goal_id',
                    $goal->id
                )
                ->update([

                    'approval_status'
                        => 'Pending',

                    'approval_info'
                        => null,

                    'approval_date'
                        => null,

                    'updated_at'
                        => now(),
                ]);

                KPIAchievementSnapshot::where(
                    'goal_id',
                    $goal->id
                )
                ->update([

                    'approval_status'
                        => 'Pending',

                    'approval_info'
                        => null,

                    'approval_date'
                        => null,

                    'updated_at'
                        => now(),
                ]);

            }

            // Update goal record
            $goal->form_data = json_encode($kpiData);
            $goal->form_status = $submit_status;

            if (!$goal->save()) {
                throw new Exception("Failed to update goal data");
            }

            // Update approval request
            $approvalRequest = ApprovalRequest::where('form_id', $goal->id)->firstOrFail();
            $approvalRequest->status = $statusRequest;
            if($approver){
                $approvalRequest->current_approval_id = $approver;
            }
            $approvalRequest->sendback_messages = null;
            $approvalRequest->sendback_to = null;
            $approvalRequest->updated_by = Auth::id();
            $approvalRequest->updated_at = now(); // Explicitly set updated_at

            if (!$approvalRequest->save()) {
                throw new Exception("Failed to update approval request");
            }

            // Always create a new approval snapshot
            $snapshot = new ApprovalSnapshots();
            $snapshot->id = Str::uuid();
            $snapshot->form_id = $goal->id;
            $snapshot->form_data = $goal->form_data;
            $snapshot->employee_id = $request->employee_id;
            $snapshot->created_by = Auth::id();

            if (!$snapshot->save()) {
                throw new Exception("Failed to create approval snapshot");
            }

            // Create initial approval record.
            // Dilewati saat goal Approved direvisi: siklus approval dimulai dari nol,
            // jadi si perevisi tidak boleh langsung tercatat sebagai approver.
            if ($user != $request->employee_id && !$wasApproved) {
                $existingApproval = Approval::where('request_id', $approvalRequest->id)
                    ->where('approver_id', Auth::user()->employee_id)
                    ->first();

                if (!$existingApproval) {
                    $approval = new Approval();
                    $approval->request_id = $approvalRequest->id;
                    $approval->approver_id = Auth::user()->employee_id;
                    $approval->created_by = Auth::id();
                    $approval->status = 'Approved';

                    if (!$approval->save()) {
                        throw new Exception("Failed to record approval");
                    }
                } else {
                    // Update the updated_at timestamp and status if needed
                    $existingApproval->updated_at = now(); // Laravel will automatically update this if you call save()
                    // Optional: update other fields
                    $existingApproval->save();
                }
            }

            DB::commit();

            return $user != $request->employee_id
                ? redirect('team-goals')->with('success', 'Goal updated successfully')
                : redirect('goals')->with('success', 'Goal updated successfully');

        } catch (Exception $e) {
            DB::rollBack();
            Log::error('Goal update failed: ' . $e->getMessage(), [
                'user' => Auth::id(),
                'goal_id' => $request->id ?? 'N/A',
                'trace' => $e->getTraceAsString()
            ]);

            return back()
                ->withInput()
                ->withErrors(['error' => 'Update failed: ' . $e->getMessage()]);
        }
    }

    // GoalController.php
    public function latest($id)
    {

        $latest = Goal::where('employee_id', $id)->orderByDesc('period')->first();

        $data = [];
        if ($latest) {
            // pastikan selalu array
            $data = is_string($latest->form_data)
                ? json_decode($latest->form_data, true)
                : $latest->form_data;
        }

        return response()->json([
            'success' => (bool) $latest,
            'data'    => $data,
        ]);
    }

    private function deleteAchievementForChangedReviewPeriod(string $goalId, string $kpiId)
    {
        KPIAchievement::where('goal_id', $goalId)
        ->where('kpi_id', $kpiId)
        ->delete();
    }

}
