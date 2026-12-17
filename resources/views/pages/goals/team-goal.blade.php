@extends('layouts_.vertical', ['page_title' => 'Team Goals'])

@section('css')
<style>
:root {
    --kpn-primary: #AB2F2B;
    --kpn-primary-hover: #8f2623;
    --kpn-primary-soft: #fdf2f2;
}
.text-primary { color: var(--kpn-primary) !important; }
.bg-primary { background-color: var(--kpn-primary) !important; color: white !important; }
.bg-primary-soft { background-color: var(--kpn-primary-soft) !important; }
.bg-primary-subtle { background-color: #f8d7d6 !important; }

.btn-primary { background-color: var(--kpn-primary) !important; border-color: var(--kpn-primary) !important; color: white !important; }
.btn-primary:hover { background-color: var(--kpn-primary-hover) !important; border-color: var(--kpn-primary-hover) !important; }
.btn-outline-primary { color: var(--kpn-primary) !important; border-color: var(--kpn-primary) !important; background-color: transparent !important;}
.btn-outline-primary:hover { background-color: var(--kpn-primary-soft) !important; color: var(--kpn-primary) !important; }
.btn-soft-primary { background-color: var(--kpn-primary-soft) !important; color: var(--kpn-primary) !important; border: 1px solid transparent !important; }
.btn-soft-primary:hover { background-color: #fae8e8 !important; }

.kpi-label { font-size: 0.65rem; letter-spacing: 0.3px; text-transform: uppercase; color: #64748b; }
.read-only-month { background-color: #ffffff; border: 1px solid #e2e8f0; border-radius: 6px; padding: 6px 4px; text-align: center; min-width: 70px; flex-shrink: 0; }
.read-only-month.has-value { background-color: var(--kpn-primary-soft); border-color: #e5b3b2; }
.mini-progress {
    width:100%;
    height:18px;
    background: #e9ecef;
    border-radius: 10px;
    overflow: hidden;
    margin-top: 0px;
}
.mini-progress-text{
    position:absolute;
    inset:0;

    display:flex;
    align-items:center;
    justify-content:center;

    font-size:.65rem;
    color:#fff;
    z-index:2;

    text-shadow:
        -1px -1px 0 #9e2a2b,
         1px -1px 0 #9e2a2b,
        -1px  1px 0 #9e2a2b,
         1px  1px 0 #9e2a2b,

         0 0 3px rgba(0,0,0,.35);
}
.mini-progress-bar.bg-primary { height: 100%; border-radius: 10px; background: linear-gradient(90deg, var(--kpn-primary) 25%, #d96865 50%, var(--kpn-primary) 75%); background-size: 200% 100%; animation: progressFlow 1.5s linear infinite; }
@keyframes progressFlow { 0% { background-position: 200% 0; } 100% { background-position: -200% 0; } }
.month-tracking-container { display: flex; overflow-x: auto; gap: 8px; padding-bottom: 8px; }
.month-tracking-container::-webkit-scrollbar { height: 4px; }
.month-tracking-container::-webkit-scrollbar-thumb { background-color: #cbd5e1; border-radius: 10px; }

.task-row { border-bottom: 1px solid #f1f5f9; padding: 1rem 0; }
.task-row:last-child { border-bottom: none; }
.col-label { font-size: 0.65rem; letter-spacing: 0.3px; color: #64748b; }
.col-value { font-size: 0.85rem; }
.small-text { font-size: 0.7rem; }

.nav-custom-pills { background-color: #f1f5f9; padding: 4px; border-radius: 8px; display: inline-flex; }
.nav-custom-pills .nav-link { color: #64748b; border-radius: 6px; font-weight: 600; padding: 6px 20px; font-size: 0.85rem; transition: all 0.2s ease; }
.nav-custom-pills .nav-link.active { background-color: #ffffff; color: var(--kpn-primary); box-shadow: 0 1px 3px rgba(0,0,0,0.05); }

.sub-tab-btn { font-size: 0.8rem; font-weight: 500; border-radius: 50px; padding: 4px 14px; transition: all 0.2s; border: 1px solid transparent; background-color: #f8fafc; color: #64748b; }
.sub-tab-btn:hover { background-color: #f1f5f9; }
.sub-tab-btn.active { background-color: var(--kpn-primary-soft) !important; color: var(--kpn-primary) !important; border-color: #e5b3b2 !important; font-weight: 600; }
.sub-tab-btn.active .badge { background-color: var(--kpn-primary) !important; color: white !important; }
.sub-tab-btn:not(.active) .badge { background-color: #cbd5e1 !important; color: white !important; }
</style>
@endsection

@section('content')
<div class="container-fluid">
    @if (session('success'))
        <div class="alert alert-success mt-3 shadow-sm border-0 py-2">
            {!! session('success') !!}
        </div>
    @endif
    @if (session('error'))
        <div class="alert alert-danger mt-3 shadow-sm border-0 py-2">
            {!! is_array(session('error'))
                ? session('error')['message']
                : session('error')
            !!}
        </div>
    @endif

    <div class="d-flex flex-column flex-xl-row justify-content-between align-items-xl-center my-3 gap-3">
        <ul class="nav nav-pills nav-custom-pills gap-1 flex-shrink-0" id="mainTab" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link active" id="tab-goal-btn" data-bs-toggle="tab" data-bs-target="#tab-goal" type="button" role="tab">
                    <i class="ri-focus-2-line me-1"></i> Goals
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="tab-achievement-btn" data-bs-toggle="tab" data-bs-target="#tab-achievement" type="button" role="tab">
                    <i class="ri-medal-line me-1"></i> Achievements
                </button>
            </li>
        </ul>

        @php $filterYear = request('filterYear'); @endphp
        <form id="formYearGoal" action="{{ route('team-goals') }}" method="GET" class="d-flex flex-column flex-sm-row gap-2 w-100 justify-content-xl-end">
            <select name="filterYear" id="filterYear" onchange="yearGoal(this)" class="form-select form-select-sm shadow-sm flex-shrink-0" style="width: auto; min-width: 110px;">
                @if ($period) <option value="{{ $period }}" {{ $period == $filterYear ? 'selected' : '' }}>Year {{ $period }}</option> @endif
                @foreach ($selectYear as $year)
                    <option value="{{ $year->period }}" {{ $year->period == $filterYear ? 'selected' : '' }}>Year {{ $year->period }}</option>
                @endforeach
            </select>
            <div class="input-group input-group-sm shadow-sm" style="max-width: 300px;">
                <span class="input-group-text bg-white border-end-0"><i class="ri-search-line text-muted"></i></span>
                <input type="search" name="customsearch" id="customsearch" value="{{ request('customsearch') }}" autocomplete="off" class="form-control border-start-0 shadow-none bg-white" placeholder="Search employee... (Enter)">
            </div>
            {{-- Search dikerjakan server: Enter men-submit form ini. Filter status
                 tiap tab dipertahankan, halaman kembali ke 1. --}}
            <input type="hidden" name="goal_status" value="{{ $goalStatus }}">
            <input type="hidden" name="ach_status" value="{{ $achStatus }}">
            <input type="hidden" name="tab" id="teamGoalActiveTab" value="{{ $activeMainTab ?? 'goal' }}">
        </form>
    </div>

    <div class="tab-content">
        <div class="tab-pane fade show active" id="tab-goal" role="tabpanel">
            <ul class="nav mb-2 flex-wrap" id="goal-filters">
                <li><a href="{{ request()->fullUrlWithQuery(['goal_status' => 'all', 'goal_page' => null, 'tab' => 'goal']) }}" class="btn sub-tab-btn {{ $goalStatus === 'all' ? 'active' : '' }}" data-filter="all">All Task <span class="badge ms-1 count-all">{{ $goalCounts['all'] }}</span></a></li>
                <li><a href="{{ request()->fullUrlWithQuery(['goal_status' => 'draft', 'goal_page' => null, 'tab' => 'goal']) }}" class="btn sub-tab-btn {{ $goalStatus === 'draft' ? 'active' : '' }}" data-filter="draft">Draft <span class="badge ms-1 count-draft">{{ $goalCounts['draft'] }}</span></a></li>
                <li><a href="{{ request()->fullUrlWithQuery(['goal_status' => 'not-initiated', 'goal_page' => null, 'tab' => 'goal']) }}" class="btn sub-tab-btn {{ $goalStatus === 'not-initiated' ? 'active' : '' }}" data-filter="not-initiated">Not Initiated <span class="badge ms-1 count-not-initiated">{{ $goalCounts['not-initiated'] }}</span></a></li>
                <li><a href="{{ request()->fullUrlWithQuery(['goal_status' => 'revision', 'goal_page' => null, 'tab' => 'goal']) }}" class="btn sub-tab-btn {{ $goalStatus === 'revision' ? 'active' : '' }}" data-filter="revision">Waiting for Revision <span class="badge ms-1 count-revision">{{ $goalCounts['revision'] }}</span></a></li>
                <li><a href="{{ request()->fullUrlWithQuery(['goal_status' => 'pending', 'goal_page' => null, 'tab' => 'goal']) }}" class="btn sub-tab-btn {{ $goalStatus === 'pending' ? 'active' : '' }}" data-filter="pending">Waiting for Approval <span class="badge ms-1 count-pending">{{ $goalCounts['pending'] }}</span></a></li>
                <li><a href="{{ request()->fullUrlWithQuery(['goal_status' => 'approved', 'goal_page' => null, 'tab' => 'goal']) }}" class="btn sub-tab-btn {{ $goalStatus === 'approved' ? 'active' : '' }}" data-filter="approved">Approved <span class="badge ms-1 count-approved">{{ $goalCounts['approved'] }}</span></a></li>
            </ul>

            <div class="card shadow-sm border-0">
                <div class="card-header bg-white border-bottom d-flex flex-column flex-md-row justify-content-between align-items-md-center py-2 gap-2">
                    <h5 class="m-0 fw-bold text-primary">Goals {{ $filterYear ?? $period }}</h5>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        @if ($canImportGoals)
                        <button type="button" class="btn btn-sm btn-soft-primary fw-medium" data-bs-toggle="modal" data-bs-target="#importModal">
                            <i class="ri-upload-cloud-2-line me-1"></i> Import Goal
                        </button>
                        @else
                        <span class="d-inline-block" title="{{ __('Goal schedule is closed') }}">
                            <button type="button" class="btn btn-sm btn-soft-primary fw-medium" disabled>
                                <i class="ri-upload-cloud-2-line me-1"></i> Import Goal
                            </button>
                        </span>
                        @endif
                        @if (count($tasks))
                        <form action="{{ route('team-goals.initiated') }}" method="POST" class="m-0">
                            @csrf
                            <input type="hidden" name="employee_id" value="{{ Auth()->user()->employee_id }}">
                            <input type="hidden" name="filterYear" value="{{ $filterYear ?? $period }}">
                            <button type="submit" class="btn btn-sm btn-outline-secondary fw-medium"><i class="ri-file-text-line me-1"></i> Goal Data</button>
                        </form>
                        @endif
                        @if (count($notasks))
                        <form action="{{ route('team-goals.notInitiated') }}" method="POST" class="m-0">
                            @csrf
                            <input type="hidden" name="employee_id" value="{{ Auth()->user()->employee_id }}">
                            <input type="hidden" name="filterYear" value="{{ $filterYear ?? $period }}">
                            <button type="submit" class="btn btn-sm btn-outline-secondary fw-medium"><i class="ri-download-cloud-2-line me-1"></i> Goal Template</button>
                        </form>
                        @endif
                        @if (count($tasks) || count($notasks))
                        <button type="button" class="btn btn-sm btn-link text-muted p-0 ms-1" data-bs-toggle="collapse" data-bs-target="#goalDownloadInfo" aria-expanded="false" aria-controls="goalDownloadInfo" title="{{ __('What is this?') }}">
                            <i class="ri-question-line fs-5"></i>
                        </button>
                        @endif
                    </div>
                </div>
                @if (count($tasks) || count($notasks))
                <div class="collapse" id="goalDownloadInfo">
                    <div class="card-body border-bottom bg-primary-soft py-3">
                        <div class="d-flex align-items-start gap-2 mb-2">
                            <i class="ri-file-text-line text-primary mt-1"></i>
                            <div style="font-size: 0.85rem;">
                                <strong class="text-dark">Goal Data</strong>
                                <div class="text-muted">{{ __('Goal Data Description') }}</div>
                            </div>
                        </div>
                        <div class="d-flex align-items-start gap-2">
                            <i class="ri-download-cloud-2-line text-primary mt-1"></i>
                            <div style="font-size: 0.85rem;">
                                <strong class="text-dark">Goal Template</strong>
                                <div class="text-muted">{{ __('Goal Template Description') }}</div>
                            </div>
                        </div>
                    </div>
                </div>
                @endif
                <div class="card-body px-3 py-1" id="goal-container">
                    @foreach ($goalList as $row)
                        @if ($row->type === 'task')
                        @php
                            $task = $row->item;
                            $subordinates = $task->subordinates;
                            $firstSubordinate = $subordinates->isNotEmpty() ? $subordinates->first() : null;
                            
                            $formStatus = $firstSubordinate ? $firstSubordinate->goal->form_status : null;
                            $goalId = $firstSubordinate ? $firstSubordinate->goal->id : null;
                            $appraisalCheck = $firstSubordinate ? $firstSubordinate->appraisalCheck : null;
                            $goalPeriod = $firstSubordinate ? $firstSubordinate->goal->period : null;
                            $createdAt = $firstSubordinate ? $firstSubordinate->formatted_created_at : null;
                            $updatedAt = $firstSubordinate ? $firstSubordinate->formatted_updated_at : null;
                            $updatedBy = $firstSubordinate ? $firstSubordinate->updatedBy : null;
                            $status = $firstSubordinate ? $firstSubordinate->status : null;
                            $approverId = $firstSubordinate ? $firstSubordinate->current_approval_id : null;
                            $sendbackTo = $firstSubordinate ? $firstSubordinate->sendback_to : null;
                            $employeeId = $firstSubordinate ? $firstSubordinate->employee_id : null;
                            $employeeName = $firstSubordinate ? $firstSubordinate->name : null;
                            $approvalLayer = $firstSubordinate ? $firstSubordinate->approvalLayer : null;
                            $accessMenu = json_decode($firstSubordinate->employee->access_menu ?? '{}', true);
                            $goals = $accessMenu['goals'] ?? null;
                            
                            $hasData = $subordinates->isNotEmpty();
                            $isDraft = $formStatus == 'Draft';
                            $isSendbackSelf = $sendbackTo == $employeeId;
                            $isAutoApproved = $firstSubordinate?->isAutoApproved;
                            $isApproved = $status == 'Approved';
                            $isPending = $status == 'Pending';

                            // Revise access: the initiator can always revise a submitted goal.
                            // In addition, the direct manager may revise a team member's already-submitted
                            // goal when that member's job level is 2A–3x and the manager is the CURRENT
                            // approver of the goal (matches current_approval_id).
                            // In all cases the goal must belong to a CURRENT/active employee record — a
                            // rehired employee's OLD employee_id (soft-deleted on exit) is never revisable.
                            $teamJobLevel = $task->employee->job_level ?? null;
                            $isRevisableLevel = $teamJobLevel !== null && $teamJobLevel >= '2A' && $teamJobLevel < '4A';
                            $goalOwnerActive = $task->employee && is_null($task->employee->deleted_at);
                            $isInitiator = Auth::user()->employee_id == ($firstSubordinate->initiated->employee_id ?? null);
                            // Submit goal bawahan oleh atasan = approval di layer-nya, jadi ikut schedule.
                            $canEditGoal = $employeeId == Auth::user()->employee_id || $firstSubordinate?->canApproveGoal;
                            $isCurrentApprover = $approverId == Auth::user()->employee_id;
                            $canReviseSubmitted = $goalOwnerActive && ($isInitiator || ($isRevisableLevel && $isCurrentApprover));

                            // Jadwal goal untuk periode ini masih berjalan (start_date <= hari ini <= end_date).
                            // Selama masih dalam range schedule, goal boleh direvisi apapun statusnya
                            // termasuk yang sudah Approved.
                            $scheduleOpen = $activePeriod && $activePeriod == $goalPeriod;

                            $rowStatus = 'approved';
                            if ($isDraft) $rowStatus = 'draft';
                            elseif ($status == 'Sendback') $rowStatus = 'revision';
                            elseif ($isPending || $isAutoApproved) $rowStatus = 'pending';

                            if (!$hasData) {
                                $badgeClass = 'bg-light text-secondary border';
                                $label = 'No Data';
                                $popover = 'No Data';
                            } elseif ($isDraft || $isSendbackSelf) {
                                $badgeClass = 'bg-secondary text-white';
                                $label = $isDraft ? 'Draft' : 'Waiting Your Revision';
                                $popover = $isDraft ? 'Draft' : 'Waiting Your Revision';
                            } elseif ($isAutoApproved || $isPending) {
                                $badgeClass = 'bg-warning text-dark';
                                $label = $isAutoApproved ? 'Auto Approved' : __($status);
                                $popover = $isAutoApproved ? '(Goals were auto-approved after you submitted PA '.$goalPeriod.')' : ($approvalLayer ? 'Manager L'.$approvalLayer.' : '.$employeeName : __($status));
                            } elseif ($isApproved) {
                                $badgeClass = 'bg-success text-white';
                                $label = __('Approved');
                                $popover = 'Approved';
                            } else {
                                $badgeClass = 'bg-light text-dark border';
                                $label = __($status);
                                $popover = $status === 'Sendback' ? $employeeName : __($status);
                            }
                        @endphp
                        <div class="task-row goal-item" data-status="{{ $row->status }}">
                            <div class="row align-items-start mx-0 w-100">
                                <div class="col-md-3 mb-2 mb-md-0 px-1 pt-1">
                                    <span class="text-uppercase d-block mb-1 col-label fw-semibold">Employee</span>
                                    <div class="fw-bold text-dark col-value lh-sm">{{ $task->employee->fullname }}</div>
                                    <div class="text-muted small-text">{{ $task->employee->employee_id }}</div>
                                </div>
                                <div class="col-6 col-md-2 mb-md-0 px-1 pt-1">
                                    <span class="text-uppercase d-block mb-1 col-label fw-semibold">Initiated Date</span>
                                    <span class="text-dark fw-medium d-block col-value">{{ $createdAt ? $createdAt : '-' }}</span>
                                </div>
                                <div class="col-6 col-md-2 mb-md-0 px-1 pt-1">
                                    <span class="text-uppercase d-block mb-1 col-label fw-semibold">Last Updated</span>
                                    <span class="text-dark fw-medium d-block col-value">{{ $updatedAt ? $updatedAt : '-' }}</span>
                                    @if($updatedBy) <span class="text-muted small-text d-block">by {{ $updatedBy->name }}</span> @endif
                                </div>
                                <div class="col-12 col-md-2 mb-md-0 mt-2 mt-md-0 px-1 pt-1">
                                    <span class="text-uppercase d-block mb-1 col-label fw-semibold">Status</span>
                                    <a href="javascript:void(0)" data-bs-id="{{ $employeeId }}" data-bs-toggle="popover" data-bs-trigger="hover focus" data-bs-content="{{ $popover }}" class="badge {{ $badgeClass }} rounded-pill py-1 px-3 text-decoration-none fw-medium">{{ $label }}</a>
                                </div>
                                <div class="col-12 col-md-3 d-flex flex-nowrap gap-2 justify-content-md-end align-items-center mt-md-0 px-1 pt-1">
                                    @if ($hasData && !$isDraft)
                                        <a href="javascript:void(0)" class="btn btn-light text-secondary border btn-sm rounded-pill px-2 btn-approval-history"
                                            data-history-url="{{ route('team-goals.approval-history', $goalId) }}"
                                            data-history-employee="{{ $task->employee->fullname ?? '' }}"
                                            data-bs-toggle="tooltip" title="{{ __('Approval History') }}"><i class="ri-history-line"></i></a>
                                    @endif
                                    @if ($scheduleOpen && $formStatus != 'Draft' && $status != 'Sendback' && !$appraisalCheck && $goals)
                                        <a id="reviseGoalBtn{{ $goalId }}"
                                            class="btn btn-sm btn-outline-warning fw-semibold rounded-pill px-3
                                            {{ $canReviseSubmitted ? '' : 'd-none' }}"

                                            href="{{ route('goals.edit', $goalId) }}"

                                            data-has-achievement="{{
                                                optional(
                                                    $firstSubordinate->goal
                                                )->hasAchievement
                                                    ? 1
                                                    : 0
                                            }}">

                                            {{ __('Revise Goal') }}

                                        </a>
                                    @endif

                                    @if ($period == $goalPeriod && $task->employee->employee_id == Auth::user()->employee_id || !$subordinates->isNotEmpty() || $formStatus == 'Draft')
                                        @if ($formStatus == 'submitted' || $formStatus == 'Approved' || $appraisalCheck)
                                            <a href="javascript:void(0)" class="btn btn-light text-secondary border btn-sm rounded-pill px-2 btn-achievement-detail"
                                                data-detail-url="{{ route('team-goals.achievement-detail', $goalId) }}"
                                                data-detail-employee="{{ $task->employee->fullname ?? '' }}"><i class="ri-file-text-line"></i></a>
                                        @endif
                                        @if ($canEditGoal)
                                        <a class="btn btn-sm btn-outline-primary fw-semibold rounded-pill px-3 {{ (Auth::user()->employee_id == ($firstSubordinate->initiated->employee_id ?? null)) ? '' : 'd-none' }}" href="{{ route('team-goals.edit', $goalId) }}" onclick="showLoader()">{{ __('Edit') }}</a>
                                        @elseif ($isInitiator)
                                        <span class="d-inline-block" title="{{ __('Goal schedule is closed') }}">
                                            <button type="button" class="btn btn-sm btn-outline-primary fw-semibold rounded-pill px-3" disabled>{{ __('Edit') }}</button>
                                        </span>
                                        @endif
                                    @else
                                        @if ($period == $goalPeriod && $approverId == Auth::user()->employee_id && $status === 'Pending' || $sendbackTo == Auth::user()->employee_id && $status === 'Sendback' || !$subordinates->isNotEmpty() || (Auth::user()->employee_id == ($firstSubordinate->initiated->employee_id ?? null)) && $status === 'Sendback' && $task->employee->employee_id != Auth::user()->employee_id)
                                            @if ($canEditGoal)
                                            <a class="btn btn-sm btn-outline-primary fw-semibold rounded-pill px-3 {{ (Auth::user()->employee_id == ($firstSubordinate->initiated->employee_id ?? null)) ? '' : 'd-none' }}" href="{{ route('team-goals.edit', $goalId) }}" onclick="showLoader()">{{ $status === 'Sendback' ? __('Revise Goal') : __('Edit') }}</a>
                                            @elseif ($isInitiator)
                                            <span class="d-inline-block" title="{{ __('Goal schedule is closed') }}">
                                                <button type="button" class="btn btn-sm btn-outline-primary fw-semibold rounded-pill px-3" disabled>{{ $status === 'Sendback' ? __('Revise Goal') : __('Edit') }}</button>
                                            </span>
                                            @endif
                                            
                                            @if ($status != 'Sendback' && Auth::user()->employee_id != ($firstSubordinate->initiated->employee_id ?? null) && !$appraisalCheck)
                                                @if ($firstSubordinate->canApproveGoal)
                                                <a href="{{ route('team-goals.approval', $goalId) }}" class="btn btn-sm btn-primary fw-medium rounded-pill px-3" onclick="showLoader()">Approve Goal</a>
                                                @else
                                                <span class="d-inline-block" title="{{ __('Goal schedule is closed') }}">
                                                    <button type="button" class="btn btn-sm btn-primary fw-medium rounded-pill px-3" disabled>Approve Goal</button>
                                                </span>
                                                @endif
                                                <a href="javascript:void(0)" class="btn btn-light text-secondary border btn-sm rounded-pill px-2 btn-achievement-detail"
                                                data-detail-url="{{ route('team-goals.achievement-detail', $goalId) }}"
                                                data-detail-employee="{{ $task->employee->fullname ?? '' }}"><i class="ri-file-text-line"></i></a>
                                            @endif
                                        @elseif ($period == $goalPeriod && $status === 'Approved' && !$appraisalCheck)
                                            {{-- <a class="btn btn-sm btn-outline-warning fw-semibold rounded-pill px-3" href="{{ route('team-goals.edit', $goalId) }}" onclick="showLoader()">{{ __('Revise Goal') }}</a> --}}
                                            <a href="javascript:void(0)" class="btn btn-light text-secondary border btn-sm rounded-pill px-2 btn-achievement-detail"
                                                data-detail-url="{{ route('team-goals.achievement-detail', $goalId) }}"
                                                data-detail-employee="{{ $task->employee->fullname ?? '' }}"><i class="ri-file-text-line"></i></a>
                                        @else
                                            <a href="javascript:void(0)" class="btn btn-light text-secondary border btn-sm rounded-pill px-2 btn-achievement-detail"
                                                data-detail-url="{{ route('team-goals.achievement-detail', $goalId) }}"
                                                data-detail-employee="{{ $task->employee->fullname ?? '' }}"><i class="ri-file-text-line"></i></a>
                                        @endif
                                    @endif
                                </div>
                            </div>
                        </div>
                        @else
                        @php
                            $notask = $row->item;
                            $index = $loop->index;
                            $managerL1 = $notask?->employee?->managerL1;
                            $employeeId = $notask->employee_id;
                            $accessMenu = json_decode($notask->employee->access_menu ?? '{}', true);
                            $goals = $accessMenu['goals'] ?? null;
                        @endphp
                        <div class="task-row goal-item" data-status="not-initiated">
                            <div class="row align-items-start mx-0 w-100">
                                <div class="col-md-3 mb-2 mb-md-0 px-1 pt-1">
                                    <span class="text-uppercase d-block mb-1 col-label fw-semibold">Employee</span>
                                    <div class="fw-bold text-dark col-value lh-sm">{{ $notask->employee->fullname }}</div>
                                    <div class="text-muted small-text">{{ $notask->employee->employee_id }}</div>
                                </div>
                                <div class="col-6 col-md-2 mb-md-0 px-1 pt-1">
                                    <span class="text-uppercase d-block mb-1 col-label fw-semibold">Initiated Date</span>
                                    <span class="text-muted fw-medium d-block col-value">-</span>
                                </div>
                                <div class="col-6 col-md-2 mb-md-0 px-1 pt-1">
                                    <span class="text-uppercase d-block mb-1 col-label fw-semibold">Last Updated</span>
                                    <span class="text-muted fw-medium d-block col-value">-</span>
                                </div>
                                <div class="col-12 col-md-2 mb-md-0 mt-2 mt-md-0 px-1 pt-1">
                                    <span class="text-uppercase d-block mb-1 col-label fw-semibold">Status</span>
                                    <a href="javascript:void(0)" data-bs-id="{{ $employeeId }}" data-bs-toggle="popover" data-bs-trigger="hover focus" data-bs-content="Employee has not set goals yet." class="badge bg-light text-secondary border rounded-pill py-1 px-3 text-decoration-none fw-medium">Not Initiated</a>
                                </div>
                                <div class="col-12 col-md-3 d-flex flex-nowrap gap-2 justify-content-md-end align-items-center mt-md-0 px-1 pt-1">
                                    @if ((!$filterYear || $filterYear == $period) && $goals && $notask->isManager)
                                        <button data-id="{{ encrypt($notask->employee->employee_id) }}" id="initiateBtn{{ $index }}" class="btn btn-outline-primary fw-medium rounded-pill btn-sm px-3">{{ __('Initiate') }}</button>
                                    @else
                                        <a href="javascript:void(0)" data-bs-id="{{ $employeeId }}" data-bs-toggle="popover" data-bs-trigger="hover focus" data-bs-content="Manager L1 : {{ $managerL1 ? $managerL1->fullname.' ('.$managerL1->employee_id.')' : '-' }}" class="badge bg-warning text-dark fw-bold rounded-pill py-2 px-3 text-decoration-none">View L1</a>
                                    @endif
                                </div>
                            </div>
                        </div>
                        @endif
                    @endforeach

                    <div id="goal-empty-state" class="py-5 text-center {{ $goalList->isEmpty() ? '' : 'd-none' }}">
                        <i class="ri-folder-open-line text-muted d-block mb-2" style="font-size: 3rem;"></i>
                        <h6 class="text-muted fw-bold">No Goals Found</h6>
                    </div>
                </div>
                @if ($goalList->hasPages())
                <div class="card-footer bg-white border-top pt-3 pb-0 small">
                    {{ $goalList->onEachSide(1)->links('pagination::bootstrap-5') }}
                </div>
                @endif
            </div>
        </div>

        <div class="tab-pane fade" id="tab-achievement" role="tabpanel">
            <ul class="nav mb-2 flex-wrap" id="ach-filters">
                <li><a href="{{ request()->fullUrlWithQuery(['ach_status' => 'all', 'ach_page' => null, 'tab' => 'ach']) }}" class="btn sub-tab-btn {{ $achStatus === 'all' ? 'active' : '' }}" data-filter="all">All Task <span class="badge ms-1 count-all">{{ $achCounts['all'] }}</span></a></li>
                <li><a href="{{ request()->fullUrlWithQuery(['ach_status' => 'draft', 'ach_page' => null, 'tab' => 'ach']) }}" class="btn sub-tab-btn {{ $achStatus === 'draft' ? 'active' : '' }}" data-filter="draft">Draft <span class="badge ms-1 count-draft">{{ $achCounts['draft'] }}</span></a></li>
                <li><a href="{{ request()->fullUrlWithQuery(['ach_status' => 'not-initiated', 'ach_page' => null, 'tab' => 'ach']) }}" class="btn sub-tab-btn {{ $achStatus === 'not-initiated' ? 'active' : '' }}" data-filter="not-initiated">Not Initiated <span class="badge ms-1 count-not-initiated">{{ $achCounts['not-initiated'] }}</span></a></li>
                <li><a href="{{ request()->fullUrlWithQuery(['ach_status' => 'revision', 'ach_page' => null, 'tab' => 'ach']) }}" class="btn sub-tab-btn {{ $achStatus === 'revision' ? 'active' : '' }}" data-filter="revision">Waiting for Revision <span class="badge ms-1 count-revision">{{ $achCounts['revision'] }}</span></a></li>
                <li><a href="{{ request()->fullUrlWithQuery(['ach_status' => 'pending', 'ach_page' => null, 'tab' => 'ach']) }}" class="btn sub-tab-btn {{ $achStatus === 'pending' ? 'active' : '' }}" data-filter="pending">Waiting for Approval <span class="badge ms-1 count-pending">{{ $achCounts['pending'] }}</span></a></li>
                <li><a href="{{ request()->fullUrlWithQuery(['ach_status' => 'approved', 'ach_page' => null, 'tab' => 'ach']) }}" class="btn sub-tab-btn {{ $achStatus === 'approved' ? 'active' : '' }}" data-filter="approved">Approved <span class="badge ms-1 count-approved">{{ $achCounts['approved'] }}</span></a></li>
            </ul>

            <div class="card shadow-sm border-0">
                <div class="card-header bg-white border-bottom d-flex flex-column flex-md-row justify-content-between align-items-md-center py-2 gap-2">
                    <h5 class="m-0 fw-bold text-primary">Achievements {{ $filterYear ?? $period }}</h5>
                     <div class="d-flex flex-wrap gap-2">
                        <button type="button" class="btn btn-sm btn-soft-primary fw-medium" data-bs-toggle="modal" data-bs-target="#importAchievementModal">
                            <i class="ri-upload-cloud-2-line me-1"></i> Import Achievement
                        </button>
                        {{-- @if (count($tasks))
                        <form action="" method="POST" class="m-0">
                            @csrf
                            <input type="hidden" name="employee_id" value="{{ Auth()->user()->employee_id }}">
                            <input type="hidden" name="filterYear" value="{{ $filterYear ?? $period }}">
                            <button type="submit" class="btn btn-sm btn-outline-secondary fw-medium"><i class="ri-file-text-line me-1"></i> Achievement Data</button>
                        </form>
                        @endif --}}
                        {{-- @if (count($notasks)) --}}
                        <form action="{{ route('team-goals.achievement') }}" method="POST" class="m-0">
                            @csrf

                            @foreach($tasks->pluck('employee_id')->unique() as $employeeId)
                                <input
                                    type="hidden"
                                    name="employee_id[]"
                                    value="{{ $employeeId }}"
                                >
                            @endforeach

                            <input
                                type="hidden"
                                name="filterYear"
                                value="{{ $filterYear ?? $period }}"
                            >

                            <button
                                type="submit"
                                class="btn btn-sm btn-outline-secondary fw-medium"
                            >
                                <i class="ri-download-cloud-2-line me-1"></i>
                                Report Achievement
                            </button>
                        </form>
                        {{-- @endif --}}
                    </div>
                </div>
                <div class="card-body px-3 py-1" id="ach-container">
                    @foreach ($achList as $row)
                        @if ($row->type === 'task')
                        @php
                            $task = $row->item;
                            $subordinates = $task->subordinates;
                            // Subordinate pertama yang punya achievement & layer 1 (dipilih di controller).
                            $firstSubordinate = $row->subordinate;

                            $goalId = $firstSubordinate->goal->id;
                            $appraisalCheck = $firstSubordinate->appraisalCheck;
                            $status = $firstSubordinate->status;
                            $isApproved = $status == 'Approved';
                            
                            $achievement = $firstSubordinate->goal->achievement_status ?? [];
                            $achievementStatus = $achievement['approval_status'] ?? null;
                            $achievementInfo = $achievement['approval_info'] ?? null;
                            $approver = $achievement['current_approver_employee'] ?? '-';
                            $date = isset($achievement['approval_date']) ? \Carbon\Carbon::parse($achievement['approval_date'])->format('d M Y H:i') : '-';
                            $achievementCreatedBy = $achievement['created_by'] ?? null;
                            $employeeId = $firstSubordinate->employee_id;

                            $achRowStatus = 'draft';
                            if ($achievementStatus == 'Approved') $achRowStatus = 'approved';
                            elseif ($achievementStatus == 'Pending') $achRowStatus = 'pending';
                            elseif ($achievementStatus == 'Rejected' || $achievementStatus == 'Sendback') $achRowStatus = 'revision';

                            $achBadgeClass = match ($achievementStatus) {
                                'Approved' => 'bg-success text-white',
                                'Pending' => 'bg-warning text-dark',
                                'Rejected', 'Sendback' => 'bg-danger text-white',
                                default => 'bg-light text-secondary border'
                            };

                            $achLabel = $achievementInfo && $achievementStatus == 'Draft' ? 'Waiting for revision' : ($achievementStatus == 'Pending' ? 'Waiting for approval' : ($achievementStatus ?? 'Not Initiated'));
                            $achPopover = $achievementStatus != 'Approved' ? "
                                <strong>Approver:</strong> {$approver}<br>
                                <strong>Status:</strong> {$achLabel}<br>
                            " : "
                                <strong>Approver:</strong> {$approver}<br>
                                <strong>Status:</strong> {$achievementStatus}<br>
                                <strong>Approval Date:</strong> {$date}
                            ";
                            $showAchPopover = !in_array($achievementStatus, [null, 'Draft']);

                            $goalFormStatus = $firstSubordinate->goal->form_status ?? null;
                            $goalSendbackTo = $firstSubordinate->sendback_to ?? null;
                            
                            if ($goalFormStatus == 'Draft' || $goalSendbackTo == $employeeId) {
                                $goalBadgeClass = 'bg-secondary text-white';
                                $goalLabel = ($goalFormStatus == 'Draft') ? 'Draft' : 'Waiting Your Revision';
                            } elseif ($firstSubordinate->isAutoApproved || $status == 'Pending') {
                                $goalBadgeClass = 'bg-warning text-dark';
                                $goalLabel = $firstSubordinate->isAutoApproved ? 'Auto Approved' : __($status);
                            } elseif ($isApproved) {
                                $goalBadgeClass = 'bg-success text-white';
                                $goalLabel = __('Approved');
                            } else {
                                $goalBadgeClass = 'bg-light text-dark border';
                                $goalLabel = __($status);
                            }
                        @endphp
                        <div class="task-row ach-item" data-status="{{ $row->status }}">
                            <div class="row align-items-start w-100 mx-0">
                                <div class="col-md-3 mb-2 mb-md-0 px-1 pt-1">
                                    <span class="text-uppercase d-block mb-1 col-label fw-semibold">Employee</span>
                                    <div class="fw-bold text-dark col-value lh-sm">{{ $task->employee->fullname }}</div>
                                    <div class="text-muted small-text">{{ $task->employee->employee_id }}</div>
                                </div>
                                <div class="col-12 col-md-3 mb-2 mb-md-0 px-1">
                                    <span class="text-uppercase d-block mb-1 col-label fw-semibold">Goal Status</span>
                                    <span class="badge {{ $goalBadgeClass }} rounded-pill py-1 px-3 fw-medium">{{ $goalLabel }}</span>
                                </div>
                                <div class="col-12 col-md-2 mb-md-0 px-1">
                                    <span class="text-uppercase d-block mb-1 col-label fw-semibold">Achievement Status</span>
                                    <a href="javascript:void(0)" data-bs-id="{{ $employeeId }}" class="badge {{ $achBadgeClass }} rounded-pill py-1 px-3 text-decoration-none fw-medium" @if($showAchPopover) data-bs-toggle="popover" data-bs-trigger="hover focus" data-bs-html="true" data-bs-content="{!! $achPopover !!}" @endif>{{ __($achLabel) }}</a>
                                </div>
                                <div class="col-12 col-md-4 d-flex flex-nowrap gap-2 justify-content-md-end align-items-center mt-2 mt-md-0 px-1 pt-1">
                                    @if($isApproved || $appraisalCheck)
                                        @if ($firstSubordinate->goal->hasAchievement && $firstSubordinate->isFirstLayer && ($achievementStatus == 'Pending' || !$achievementInfo))
                                            <a href="{{ ($achievementStatus === 'Approved' || $achievementCreatedBy === Auth::user()->id) ? route('goals.update-achievement', $goalId) : route('goals.approval-achievement', $goalId) }}" class="btn btn-sm btn-outline-primary fw-medium rounded-pill px-3">
                                                {{ ($achievementStatus === 'Approved' || $achievementCreatedBy === Auth::user()->id) ? 'Update Achievement' : 'Approve Achievement' }}
                                            </a>
                                        @endif
                                    @else
                                        <span class="d-inline-block" tabindex="0" data-bs-toggle="popover" data-bs-trigger="hover focus" data-bs-content="Goal must be approved before updating achievement.">
                                            <button class="btn btn-sm btn-outline-secondary fw-medium rounded-pill px-3 opacity-50" type="button" disabled style="pointer-events: none;">Update Achievement</button>
                                        </span>
                                    @endif
                                    <a href="javascript:void(0)" class="btn btn-light text-secondary border btn-sm rounded-pill px-2 btn-achievement-detail"
                                                data-detail-url="{{ route('team-goals.achievement-detail', $goalId) }}"
                                                data-detail-employee="{{ $task->employee->fullname ?? '' }}"><i class="ri-file-text-line"></i></a>
                                </div>
                            </div>
                        </div>
                        @elseif ($row->type === 'noach')
                        @php
                            $achievementList = $row->item;

                            $hasData = $achievementList ? true : false;
                            $isDraft = $achievementList?->goal?->form_status == 'Draft';
                            $isSendbackSelf = ($achievementList?->sendback_to != null) && ($achievementList?->sendback_to == $achievementList?->employee_id);
                            $isAutoApproved = $achievementList?->isAutoApproved;
                            $isApproved = $achievementList?->status == 'Approved';
                            $isPending = $achievementList?->status == 'Pending';
                            $employeeId = $achievementList?->employee_id;
                            $goalId = $achievementList?->goal?->id;

                            if (!$hasData) {
                                $badgeClass = 'bg-light text-secondary border';
                            } elseif ($isDraft || $isSendbackSelf) {
                                $badgeClass = 'bg-secondary text-white';
                            } elseif ($isAutoApproved || $isPending) {
                                $badgeClass = 'bg-warning text-dark';
                            } elseif ($isApproved) {
                                $badgeClass = 'bg-success text-white';
                            } else {
                                $badgeClass = 'bg-light text-dark border';
                            }

                            $label = !$hasData ? 'No Data' : ($isDraft ? 'Draft' : ($isAutoApproved ? 'Auto Approved' : ($isApproved ? __('Approved') : ($isSendbackSelf ? 'Waiting Your Revision' : __($achievementList?->status)))));

                            $popover = '';
                            if (!$hasData) {
                                $popover = 'No Data';
                            } elseif ($isDraft) {
                                $popover = 'Draft';
                            } elseif ($isAutoApproved) {
                                $popover = '(Goals were auto-approved after you submitted PA '.$achievementList?->goal?->period.')';
                            } elseif ($achievementList?->approvalLayer && !$isApproved) {
                                $popover = 'Manager L'.$achievementList?->approvalLayer.' : '.$achievementList?->name;
                            } elseif ($achievementList?->status === 'Sendback') {
                                $popover = $achievementList?->name;
                            } else {
                                $popover = 'Approved';
                            }
                        @endphp
                        <div class="task-row ach-item" data-status="not-initiated">
                            <div class="row align-items-start w-100 mx-0">
                                <div class="col-md-3 mb-2 mb-md-0 px-1 pt-1">
                                    <span class="text-uppercase d-block mb-1 col-label fw-semibold">Employee</span>
                                    <div class="fw-bold text-dark col-value lh-sm">{{ $achievementList?->employee?->fullname ?? '-' }}</div>
                                    <div class="text-muted small-text">{{ $achievementList?->employee?->employee_id ?? '-' }}</div>
                                </div>
                                <div class="col-12 col-md-3 mb-2 mb-md-0 px-1">
                                    <span class="text-uppercase d-block mb-1 col-label fw-semibold">Goal Status</span>
                                    <a href="javascript:void(0)" data-bs-id="{{ $employeeId }}" data-bs-toggle="popover" data-bs-trigger="hover focus" data-bs-content="{{ $popover }}" class="badge {{ $badgeClass }} rounded-pill py-1 px-3 text-decoration-none fw-medium">{{ $label }}</a>
                                </div>
                                <div class="col-12 col-md-2 mb-md-0 px-1">
                                    <span class="text-uppercase d-block mb-1 col-label fw-semibold">Achievement Status</span>
                                    <span class="badge bg-light text-secondary border rounded-pill py-1 px-3 text-decoration-none fw-medium">Not Initiated</span>
                                </div>
                                <div class="col-12 col-md-4 d-flex flex-nowrap gap-2 justify-content-md-end align-items-center mt-2 mt-md-0 px-1 pt-1">
                                    @php
                                        $formData = json_decode($achievementList->goal->form_data, true);

                                        $hasReviewPeriod = collect($formData)->contains(function ($item) {
                                            return isset($item['review_period']) && !empty(trim($item['review_period']));
                                        });
                                    @endphp

                                    @if($hasReviewPeriod)
                                        @if($isApproved || $isAutoApproved)
                                            <a href="{{ route('goals.update-achievement', $achievementList?->form_id) }}" class="btn btn-sm btn-outline-warning fw-medium rounded-pill px-3">Update Achievement</a>
                                        @else
                                            <span class="d-inline-block" tabindex="0" data-bs-toggle="popover" data-bs-trigger="hover focus" data-bs-content="Goal must be approved before updating achievement.">
                                                <button class="btn btn-sm btn-outline-secondary fw-medium rounded-pill px-3 opacity-50" type="button" disabled style="pointer-events: none;">Update Achievement</button>
                                            </span>
                                        @endif
                                        @if($goalId)
                                            <a href="javascript:void(0)" class="btn btn-light text-secondary border btn-sm rounded-pill px-2 btn-achievement-detail"
                                                data-detail-url="{{ route('team-goals.achievement-detail', $goalId) }}"
                                                data-detail-employee="{{ $achievementList?->employee?->fullname ?? '' }}"><i class="ri-file-text-line"></i></a>
                                        @endif
                                    @endif
                                </div>
                            </div>
                        </div>
                        @else
                        @php
                            $notask = $row->item;
                            $employeeId = $notask->employee_id;
                        @endphp
                        <div class="task-row ach-item" data-status="not-initiated">
                            <div class="row align-items-start w-100 mx-0">
                                <div class="col-md-3 mb-2 mb-md-0 px-1 pt-1">
                                    <span class="text-uppercase d-block mb-1 col-label fw-semibold">Employee</span>
                                    <div class="fw-bold text-dark col-value lh-sm">{{ $notask->employee->fullname }}</div>
                                    <div class="text-muted small-text">{{ $notask->employee->employee_id }}</div>
                                </div>
                                <div class="col-12 col-md-3 mb-2 mb-md-0 px-1">
                                    <span class="text-uppercase d-block mb-1 col-label fw-semibold">Goal Status</span>
                                    <a href="javascript:void(0)" data-bs-id="{{ $employeeId }}" data-bs-toggle="popover" data-bs-trigger="hover focus" data-bs-content="Employee has not set goals yet." class="badge bg-light text-secondary border rounded-pill py-1 px-3 text-decoration-none fw-medium">Not Initiated</a>
                                </div>
                                <div class="col-12 col-md-2 mb-md-0 px-1">
                                    <span class="text-uppercase d-block mb-1 col-label fw-semibold">Achievement Status</span>
                                    <span class="badge bg-light text-secondary border rounded-pill py-1 px-3 text-decoration-none fw-medium">Not Initiated</span>
                                </div>
                                <div class="col-12 col-md-4 d-flex flex-nowrap gap-2 justify-content-md-end align-items-center mt-2 mt-md-0 px-1 pt-1">
                                    <span class="d-inline-block" tabindex="0" data-bs-toggle="popover" data-bs-trigger="hover focus" data-bs-content="Goal must be approved before updating achievement.">
                                        <button class="btn btn-sm btn-outline-secondary fw-medium rounded-pill px-3 opacity-50" type="button" disabled style="pointer-events: none;">Update Achievement</button>
                                    </span>
                                </div>
                            </div>
                        </div>
                        @endif
                    @endforeach

                    <div id="ach-empty-state" class="py-5 text-center {{ $achList->isEmpty() ? '' : 'd-none' }}">
                        <i class="ri-medal-line text-muted d-block mb-2" style="font-size: 3rem;"></i>
                        <h6 class="text-muted fw-bold">No Achievements Found</h6>
                    </div>
                </div>
                @if ($achList->hasPages())
                <div class="card-footer bg-white border-top pt-3 pb-0 small">
                    {{ $achList->onEachSide(1)->links('pagination::bootstrap-5') }}
                </div>
                @endif
            </div>
        </div>
    </div> 
</div>

<div class="modal fade" id="modalApprovalHistory" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-light border-bottom px-4 py-3">
                <h6 class="modal-title text-dark fw-bold mb-0"><i class="ri-history-line me-2 text-primary"></i>{{ __('Approval History') }}<span id="approvalHistoryEmployee"></span></h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-0 bg-white" id="approvalHistoryBody">
                <div class="p-5 text-center text-muted">
                    <div class="spinner-border spinner-border-sm me-2" role="status"></div>{{ __('Loading') }}...
                </div>
            </div>
        </div>
    </div>
</div>

{{-- Modal "Achievement Details" — SATU shell, isinya dimuat lewat AJAX.

     Dulu di sini ada @foreach ($tasks as $task) yang merender satu modal
     lengkap per baris: 43 modal x ~67 KB = 2,9 MB dari 3,75 MB halaman (77%),
     padahal user paling banyak membuka satu. Sekarang isinya diambil saat
     modal dibuka, sama seperti modalApprovalHistory di atas. --}}
<div class="modal fade" id="modalAchievementDetail" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-light border-bottom px-4 py-3">
                <h6 class="modal-title text-dark fw-bold mb-0"><i class="ri-file-list-3-line me-2 text-primary"></i>Achievement Details<span id="achievementDetailEmployee"></span></h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-0 bg-white" id="achievementDetailBody">
                <div class="p-5 text-center text-muted">
                    <div class="spinner-border spinner-border-sm me-2" role="status"></div>{{ __('Loading') }}...
                </div>
            </div>
            <div class="modal-footer bg-light border-top py-2">
                <button type="button" class="btn btn-sm btn-light border fw-medium px-4 text-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="importModal" tabindex="-1" aria-labelledby="importModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-light border-bottom py-3">
                <h6 class="modal-title fw-bold text-dark m-0" id="importModalLabel"><i class="ri-upload-cloud-2-line me-2 text-primary"></i>Import Goal</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="importGoal" action="{{ route('importgoalsmanager') }}" method="POST" enctype="multipart/form-data">
                @csrf
                <div class="modal-body p-4">
                    <div class="alert bg-primary-subtle border-0 shadow-sm mb-4">
                        <strong class="d-block mb-2 text-primary" style="font-size: 0.85rem;"><i class="ri-information-line me-1"></i> Notes:</strong>
                        <ul class="mb-0 ps-3 text-dark" style="font-size: 0.85rem;">
                            <li>{!! __('Note Import Goal Data') !!}</li>
                            <li>{!! __('Note Import Goal Template') !!}</li>
                            {{-- <li>{!! __('Note Import Goal Download Location', ['tab' => __('Not Initiated'), 'download' => __('Download')]) !!}</li> --}}
                        </ul>
                    </div>
                    <div class="form-group mb-0">
                        <label for="file" class="fw-bold text-dark mb-2" style="font-size: 0.85rem;">Upload File</label>
                        <input type="file" name="file" id="file" class="form-control form-control-sm shadow-sm" required>
                    </div>
                </div>
                <div class="modal-footer bg-light border-top py-2">
                    <button type="button" class="btn btn-sm btn-light text-secondary border fw-medium px-4" data-bs-dismiss="modal">Close</button>
                    <button type="submit" id="importGoalsButton" class="btn btn-sm btn-primary fw-medium px-4">
                        <span class="spinner-border spinner-border-sm me-1 d-none" role="status" aria-hidden="true"></span>
                        Import
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<div class="modal fade" id="importAchievementModal" tabindex="-1" aria-labelledby="importModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-light border-bottom py-3">
                <h6 class="modal-title fw-bold text-dark m-0" id="importModalLabel"><i class="ri-upload-cloud-2-line me-2 text-primary"></i>Import Achievement</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form action="{{ route('importAchievement.submit') }}" method="POST" enctype="multipart/form-data">
                @csrf
                <div class="modal-body p-4">
                    <div class="alert bg-primary-subtle border-0 shadow-sm mb-4">
                        <strong class="d-block mb-2 text-primary" style="font-size: 0.85rem;"><i class="ri-information-line me-1"></i> Notes:</strong>
                        <ul class="mb-0 ps-3 text-dark" style="font-size: 0.85rem;">
                            <li>{{ __('Note Import Achievement Manager') }}<strong><br> "Report Achievement"</strong></li>
                        </ul>
                    </div>
                    <div class="form-group mb-3">
                        <label for="year" class="fw-bold text-dark mb-2" style="font-size: 0.85rem;">Year Period</label>
                        <select name="year" id="year" class="form-control form-control-sm shadow-sm">
                            <option value="{{ now()->subYear()->format('Y') }}"
                                {{ old('period', now()->format('Y')) == now()->subYear()->format('Y') ? 'selected' : '' }}>
                                {{ now()->subYear()->format('Y') }}
                            </option>
    
                            <option value="{{ now()->format('Y') }}"
                                {{ old('period', now()->format('Y')) == now()->format('Y') ? 'selected' : '' }}>
                                {{ now()->format('Y') }}
                            </option>
                        </select>
                    </div>
                    <div class="form-group mb-0">
                        <label for="file" class="fw-bold text-dark mb-2" style="font-size: 0.85rem;">Upload File</label>
                        <input type="file" name="file" id="file" class="form-control form-control-sm shadow-sm" required>
                        <input type="hidden" name="type" id="type" value="team">
                    </div>
                </div>
                <div class="modal-footer bg-light border-top py-2">
                    <button type="button" class="btn btn-sm btn-light text-secondary border fw-medium px-4" data-bs-dismiss="modal">Close</button>
                    <button type="submit" id="importGoalsButton" class="btn btn-sm btn-primary fw-medium px-4">
                        <span class="spinner-border spinner-border-sm me-1 d-none" role="status" aria-hidden="true"></span>
                        Import
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection

@push('scripts')
@if(
    Session::has('error') &&
    is_array(Session::get('error')) &&
    isset(Session::get('error')['message'])
)
<script>
  document.addEventListener('DOMContentLoaded', function () {
    Swal.fire({
      icon: "error",
      title: "{{ Session::get('error')['title'] ?? 'Error' }}",
      text: "{{ Session::get('error')['message'] }}",
      confirmButtonText: "OK",
    });
  });
</script>
@endif
<script>
    window.onpageshow = function(event) {
        if (event.persisted) {
            hideLoader();
        }
    };
    document.addEventListener(
        'click',
        function(e){

            const button =
                e.target.closest(
                    '[id^="reviseGoalBtn"]'
                );

            if(!button){
                return;
            }

            // STOP href default dulu
            e.preventDefault();

            const hasAchievement =
                Number(
                    button.dataset
                        .hasAchievement
                );

            // langsung redirect jika tidak ada achievement
            if(
                hasAchievement !== 1
            ){

                showLoader();

                window.location =
                    button.href;

                return;
            }

            // popup jika ada achievement
            Swal.fire({

                icon:'warning',

                title:
                    'Revise Goal?',

                html:`
                    Changes to goals /
                    targets will reset
                    the current
                    achievement progress.

                    <br><br>

                    Existing achievements
                    including Draft,
                    Pending Approval
                    and Approved
                    will be returned
                    to Pending.

                    <br><br>

                    Continue?
                `,

                showCancelButton:true,

                confirmButtonText:
                    'Continue',

                cancelButtonText:
                    'Cancel',

                confirmButtonColor:
                    '#AB2F2B',
                reverseButtons: true,

            }).then(result => {

                if(
                    result.isConfirmed
                ){

                    showLoader();

                    window.location =
                        button.href;
                }

            });

        }
    );

</script>
<script>
    document.addEventListener('click', function (e) {
        const button = e.target.closest('.btn-approval-history');
        if (!button) {
            return;
        }

        e.preventDefault();

        const body = document.getElementById('approvalHistoryBody');
        const employee = document.getElementById('approvalHistoryEmployee');

        employee.textContent = button.dataset.historyEmployee ? ' - ' + button.dataset.historyEmployee : '';
        body.innerHTML = '<div class="p-5 text-center text-muted"><div class="spinner-border spinner-border-sm me-2" role="status"></div>{{ __('Loading') }}...</div>';

        bootstrap.Modal.getOrCreateInstance(document.getElementById('modalApprovalHistory')).show();

        fetch(button.dataset.historyUrl, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error(response.status);
                }
                return response.text();
            })
            .then(function (html) {
                body.innerHTML = html;
            })
            .catch(function () {
                body.innerHTML = '<div class="p-5 text-center text-muted">{{ __('Failed to load approval history.') }}</div>';
            });
    });
</script>
<script>
    // Isi modal "Achievement Details" dimuat saat dibuka, bukan di-render
    // untuk semua baris sekaligus. Pola & penanganan errornya sama persis
    // dengan handler approval-history di atas.
    document.addEventListener('click', function (e) {
        const button = e.target.closest('.btn-achievement-detail');
        if (!button) {
            return;
        }

        e.preventDefault();

        const body = document.getElementById('achievementDetailBody');
        const employee = document.getElementById('achievementDetailEmployee');

        employee.textContent = button.dataset.detailEmployee ? ' - ' + button.dataset.detailEmployee : '';
        body.innerHTML = '<div class="p-5 text-center text-muted"><div class="spinner-border spinner-border-sm me-2" role="status"></div>{{ __('Loading') }}...</div>';

        bootstrap.Modal.getOrCreateInstance(document.getElementById('modalAchievementDetail')).show();

        fetch(button.dataset.detailUrl, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error(response.status);
                }
                return response.text();
            })
            .then(function (html) {
                body.innerHTML = html;
            })
            .catch(function () {
                body.innerHTML = '<div class="p-5 text-center text-muted">{{ __('Failed to load achievement details.') }}</div>';
            });
    });
</script>
<script>
document.addEventListener("DOMContentLoaded", function () {
    // Search, filter status dan pagination dikerjakan server
    // (TeamGoalController::index). Script ini hanya mengatur tab utama
    // Goals/Achievements: ?tab= dari link filter/pagination menang, kalau tidak
    // ada pakai tab terakhir di localStorage. Input hidden "tab" di form search
    // ikut diperbarui supaya search tetap di tab yang sedang dibuka.
    const tabInput = document.getElementById('teamGoalActiveTab');
    const tabButtonIds = { goal: 'tab-goal-btn', ach: 'tab-achievement-btn' };
    const tabKeyById = { 'tab-goal-btn': 'goal', 'tab-achievement-btn': 'ach' };

    document.querySelectorAll('#mainTab button[data-bs-toggle="tab"]').forEach(tab => {
        tab.addEventListener('shown.bs.tab', function (e) {
            try { localStorage.setItem('activeTeamGoalTab', e.target.id); } catch (err) {}
            if (tabInput) tabInput.value = tabKeyById[e.target.id] || 'goal';
        });
    });

    const serverTab = @json($activeMainTab);
    let savedTabId = serverTab ? tabButtonIds[serverTab] : null;
    if (!savedTabId) {
        try { savedTabId = localStorage.getItem('activeTeamGoalTab'); } catch (err) {}
    }
    const savedTab = savedTabId ? document.getElementById(savedTabId) : null;
    if (savedTab) {
        new bootstrap.Tab(savedTab).show();
        if (tabInput) tabInput.value = tabKeyById[savedTabId] || 'goal';
    }

    document.querySelectorAll('.mini-progress-bar').forEach(function (el) {
        setTimeout(() => {
            el.style.width = el.dataset.width;
        }, 100);
    });
});
</script>
@endpush