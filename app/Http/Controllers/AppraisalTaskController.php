<?php

namespace App\Http\Controllers;

use App\Models\Achievements;
use App\Models\Appraisal;
use App\Models\AppraisalContributor;
use App\Models\Approval;
use App\Models\ApprovalLayerAppraisal;
use App\Models\ApprovalLog;
use App\Models\ApprovalRequest;
use App\Models\ApprovalSnapshots;
use App\Models\Calibration;
use App\Models\Employee;
use App\Models\EmployeeAppraisal;
use App\Models\Goal;
use App\Models\KpiUnits;
use App\Models\MasterCalibration;
use App\Models\Schedule;
use App\Services\AppService;
use App\Services\KPIService;
use App\Support\AppraisalLayerPeriod;
use App\Support\AppraisalUploadLimit;
use App\Support\PaScheduleAccess;
use App\Support\Propose360Assignment;
use Carbon\Carbon;
use Exception;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpParser\Node\Expr\Empty_;
use stdClass;

use function PHPUnit\Framework\isEmpty;

class AppraisalTaskController extends Controller
{
    protected $category;
    protected $user;
    protected $appService;
    protected $period;

    public function __construct(AppService $appService)
    {
        $this->appService = $appService;
        $this->user = Auth::user()->employee_id;
        $this->category = 'Appraisal';
        $this->period = $this->appService->appraisalPeriod();
    }

    public function index(Request $request) {
        try {
            // Eager loading related models
            $employee = EmployeeAppraisal::with(['schedule'])->first();

            $user = $this->user;
            $period = $this->appService->appraisalPeriod();
            $filterYear = $request->input('filterYear');

            if ($filterYear && $filterYear != '') {
                $period = $filterYear;
            }

            // Get dataTeams and filter contributors in one pass
            $isCurrentPeriod = !$filterYear || $filterYear == $this->appService->appraisalPeriod();
            AppraisalLayerPeriod::view($period); // layer ikut periode yang dilihat

            $dataTeams = ApprovalLayerAppraisal::with([
                    'approver',
                    'contributors' => function ($query) use ($user, $period) {
                        $query->where('contributor_id', $user)
                            ->where('period', $period);
                    },
                    'goal' => function ($query) use ($period) {
                        $query->where('period', $period);
                    },
                ])
                ->where('approver_id', $user)
                ->where('layer_type', 'manager')
                ->whereHas('employee', function ($query) use ($isCurrentPeriod, $period) {
                    $query->inPeriod($period);
                    if ($isCurrentPeriod) {
                        PaScheduleAccess::constrainToOpen($query);
                    }
                })
                ->when(!$isCurrentPeriod, function ($query) use ($period) {
                    $query->whereHas('appraisal', function ($query) use ($period) {
                        $query->where('period', $period);
                    });
                })
                ->whereDoesntHave('appraisal', fn ($query) => $query->employeeDraftHiddenFrom($user, $period))
                ->get();

            // Filter contributors for 'dataTeams' that are empty
            $notifDataTeams = 0;

            if ($isCurrentPeriod) {
                $filteredDataTeams = $dataTeams->filter(
                    fn ($item) => $item->contributors->isEmpty() && $item->goal->isNotEmpty()
                );

                $notifDataTeams = $filteredDataTeams->count();
            }

            // Get data360 and filter contributors and appraisal in one pass
            $data360 = ApprovalLayerAppraisal::with(['approver', 'contributors' => function($query) use ($period) {
                $query->where('contributor_id', Auth::user()->employee_id)->where('period', $period);
            }, 'appraisal' => function($query) use ($period) {
                $query->where('period', $period);
            }])
            ->where('approver_id', $user)
            ->whereNotIn('layer_type', ['manager', 'calibrator'])
            ->whereHas('employee', function ($query) use ($period) {
                PaScheduleAccess::constrainToOpen($query->inPeriod($period));
            })
            ->get()
            ->filter(fn($item) => $item->appraisal !== null && $item->contributors->isEmpty());

            // Karyawan di luar assignment Propose 360 tidak jadi tugas 360.
            $excluded360 = Propose360Assignment::excludedFrom360Ids($data360->pluck('employee_id'));
            $data360 = $data360->reject(fn ($item) => in_array((string) $item->employee_id, $excluded360, true));

            $notifData360 = $data360->count();

            // Pluck contributors data
            $contributors = $data360->pluck('contributors');

            $parentLink = __('Appraisal');
            $link = __('Task Box');

            $selectYear = Schedule::withTrashed()
                ->where('event_type', 'schedulepa')
                ->where('schedule_periode', '!=', $period)
                ->selectRaw('DISTINCT schedule_periode as period')
                ->orderBy('period', 'ASC')
                ->get();

            return view('pages.appraisals-task.app', compact('notifDataTeams', 'notifData360', 'contributors', 'link', 'parentLink', 'period', 'selectYear'));

        } catch (Exception $e) {
            Log::error('Error in index method: ' . $e->getMessage());

            // Return empty data to be consumed in the Blade template
            return view('pages.appraisals-task.app', [
                'data' => [],
                'link' => 'Task Box',
                'parentLink' => 'Appraisal',
                'contributors' => [],
                'notifDataTeams' => null,
                'notifData360' => null
            ]);
        }
    }

public function getTeamData(Request $request)
    {
        $user = $this->user;
        $period = $this->appService->appraisalPeriod();
        $filterYear = $request->input('filterYear');

        if ($filterYear && $filterYear != '') {
            $period = $filterYear;
        }

        $isCurrentPeriod = !$filterYear || $filterYear == $this->appService->appraisalPeriod();
        AppraisalLayerPeriod::view($period); // layer ikut periode yang dilihat

        $datas = ApprovalLayerAppraisal::with([
            'employee' => function ($query) use ($period) {
                $query->inPeriod($period);
            },
            'approver',
            'contributors' => function ($query) use ($user, $period) {
                $query->where('contributor_id', $user)
                    ->where('period', $period);
            },
            'goal' => function ($query) use ($period) {
                $query->where('period', $period);
            },
            'approvalRequest' => function ($query) use ($period, $user) {
                $query->where('category', 'Appraisal')
                    ->where('period', $period)
                    ->where('current_approval_id', $user);
            },
            'appraisal'
        ])
        // Semua periode: karyawan harus ikut periode itu (resign tetap, terminate
        // dari PA keluar). Schedule PA hanya dicek untuk periode berjalan.
        ->whereHas('employee', function ($query) use ($period, $isCurrentPeriod) {
            $query->inPeriod($period);
            if ($isCurrentPeriod) {
                PaScheduleAccess::constrainToOpen($query);
            }
        })
        ->when(!$isCurrentPeriod, function ($query) use ($period, $user) {
            $query->whereHas('appraisal', function ($query) use ($period) {
                $query->where('period', $period);
            });
        })
        ->whereDoesntHave('appraisal', fn ($q) => $q->employeeDraftHiddenFrom($user, $period))
        ->where('approver_id', $user)
        ->where('layer_type', 'manager')
        ->get();

        // Dulu satu query Calibration::exists() per baris; sekarang sekali
        // untuk semua karyawan di tabel ini.
        $calibratedEmployees = $datas->isEmpty() ? collect() : Calibration::whereIn('employee_id', $datas->pluck('employee_id')->unique()->values())
            ->where('status', 'Approved')
            ->where('period', $period)
            ->distinct()
            ->pluck('employee_id')
            ->flip();

        $datas->each(function ($item) use ($period, $calibratedEmployees) {
            $goalData = optional($item->goal->first())->form_data;
            $appraisalData = optional($item->contributors->first())->form_data;

            if (!$appraisalData) return;

            $goalDataArr = json_decode($goalData ?? '[]', true);
            $appraisalArr = json_decode($appraisalData ?? '[]', true);
            $employeeData = $item->employee ?? null;

            $formData = $this->appService->combineFormData(
                $appraisalArr,
                $goalDataArr,
                'employee',
                $employeeData,
                $period
            );

            // Simpan nilai total score secara fleksibel
            foreach ($formData as $key => $value) {
                if (Str::startsWith($key, 'total')) {
                    $column = Str::of($key)
                        ->replaceFirst('total', '')
                        ->snake()
                        ->__toString();

                    $item->{$column} = round((float) $value, 2);
                }
            }

            // Cek calibration
            $item->calibrationCheck = $calibratedEmployees->has($item->employee_id);
        });

        $approverLabels = $this->currentApproverLabels($datas, $period);

        $data = $datas->map(function ($team, $index) use ($isCurrentPeriod, $approverLabels) {
            $employee = $team->employee;
            $goal = $team->goal->first();
            $contributor = $team->contributors->first();
            $approvalReq = $team->approvalRequest->first();

            if (!$employee || !$goal) return null;

            // ambil semua kolom score yang muncul dari loop di atas
            $scoreKeys = collect($team->getAttributes())
                ->filter(fn($v, $k) => Str::contains($k, 'score'))
                ->keys()
                ->toArray();

            $scores = [];
            foreach ($scoreKeys as $key) {
                $scores[$key] = $team->{$key};
            }

            return [
                'index' => $index + 1,
                'employee' => [
                    'fullname'      => $employee->fullname ?? '-',
                    'employee_id'   => $employee->employee_id ?? '-',
                    'designation'   => $employee->designation_name ?? '-',
                    'office_area'   => $employee->office_area ?? '-',
                    'group_company' => $employee->group_company ?? '-',
                ],
                'kpi' => array_merge(['kpi_status' => (bool) $contributor], $scores),
                'calibrationCheck' => $team->calibrationCheck ?? false,
                'contributorStatus' => $contributor->status ?? '-',
                'currentApprover' => $approverLabels[$employee->employee_id] ?? null,
                'approval_date' => $contributor
                    ? $this->appService->formatDate($contributor->created_at)
                    : ($approvalReq ? $this->appService->formatDate($approvalReq->created_at) : '-'),
                'action' => view('components.action-buttons', ['team' => $team, 'isCurrentPeriod' => $isCurrentPeriod])->render(),
            ];
        })->filter()->values();

        return response()->json($data);
    }

    public function get360Data(Request $request)
    {
        $user = $this->user;
        $period = $this->appService->appraisalPeriod();
        $filterYear = $request->input('filterYear');
        $isCurrentPeriod = !$filterYear || $filterYear == $this->appService->appraisalPeriod();

        if ($filterYear && $filterYear != '') {
            $period = $filterYear;
        }
        AppraisalLayerPeriod::view($period); // layer ikut periode yang dilihat

        $datas = ApprovalLayerAppraisal::with([
            'employee' => function ($query) use ($period) {
                $query->inPeriod($period)->whereRaw('json_valid(access_menu)')
                      ->whereJsonContains('access_menu', ['accesspa' => 1]);
            },
            'approver',
            'contributors' => function ($query) use ($user, $period) {
                $query->where('contributor_id', $user)
                      ->where('period', $period);
            },
            'goal' => function ($query) use ($period) {
                $query->where('period', $period);
            },
            'approvalRequest' => function ($query) use ($period) {
                $query->where('category', 'Appraisal')
                      ->where('period', $period);
            }
        ])
        ->whereHas('employee', function ($query) use ($period) {
            $query->inPeriod($period)->whereRaw('json_valid(access_menu)')
                  ->whereJsonContains('access_menu', ['accesspa' => 1]);
        })
        ->where('approver_id', $user)
        ->whereIn('layer_type', ['peers', 'subordinate'])
        // Review 360 tidak menunggu karyawan memulai PA (dulu ->has('approvalRequest'), yang juga
        // tidak per periode). Cukup goal periode ini ada, karena form 360 dibangun dari goal.
        ->whereHas('goal', function ($query) use ($period) {
            $query->where('period', $period);
        })
        ->get();

        // Periode berjalan: karyawan di luar assignment Propose 360 tidak
        // tampil di 360 Task walau admin sudah mengisi peers/subordinate.
        // Periode lalu dibiarkan apa adanya (riwayat).
        if ($isCurrentPeriod) {
            $excluded360 = Propose360Assignment::excludedFrom360Ids($datas->pluck('employee_id'));
            $datas = $datas->reject(fn ($item) => in_array((string) $item->employee_id, $excluded360, true))->values();
        }

        // Dulu satu query Calibration::exists() per baris; sekarang sekali
        // untuk semua karyawan di tabel ini.
        $calibratedEmployees = $datas->isEmpty() ? collect() : Calibration::whereIn('employee_id', $datas->pluck('employee_id')->unique()->values())
            ->where('status', 'Approved')
            ->where('period', $period)
            ->distinct()
            ->pluck('employee_id')
            ->flip();

        $datas->each(function ($item) use ($period, $calibratedEmployees) {
            $goalData = optional($item->goal->first())->form_data;
            $appraisalData = optional($item->contributors->first())->form_data;

            if (!$appraisalData) return;

            $goalDataArr = json_decode($goalData ?? '[]', true);
            $appraisalArr = json_decode($appraisalData ?? '[]', true);

            $employeeData = $item->employee ?? null;

            $formData = $this->appService->combineFormData(
                $appraisalArr,
                $goalDataArr,
                'employee',
                $employeeData,
                $period
            );

            // Simpan nilai total score secara fleksibel
            foreach ($formData as $key => $value) {
                if (Str::startsWith($key, 'total')) {
                    $column = Str::of($key)
                        ->replaceFirst('total', '')
                        ->snake()
                        ->__toString();

                    $item->{$column} = round((float) $value, 2);
                }
            }

            // Cek calibration
            $item->calibrationCheck = $calibratedEmployees->has($item->employee_id);
        });

        // Form 360 tidak punya approval flow: status yang tampil "Submitted"
        // (bukan "Approved") dan tidak ada popover approver.
        $status360 = fn ($contributor) => !$contributor
            ? '-'
            : (strcasecmp((string) $contributor->status, 'Approved') === 0 ? 'Submitted' : $contributor->status);

        // 360 yang schedule-nya sudah ditutup tetap tampil, tapi tidak bisa diisi/direvisi.
        $openIds = PaScheduleAccess::openIds($datas->pluck('employee_id'));

        // Format data untuk DataTables
        $data = $datas->map(function ($team, $index) use ($isCurrentPeriod, $status360, $openIds) {
            $employee = $team->employee;
            $goal = $team->goal->first();
            $contributor = $team->contributors->first();

            if (!$employee || !$goal) return null;

            // Ambil semua kolom score yang ter-generate di atas
            $scoreKeys = collect($team->getAttributes())
                ->filter(fn($v, $k) => Str::contains($k, 'score'))
                ->keys()
                ->toArray();

            $scores = [];
            foreach ($scoreKeys as $key) {
                $scores[$key] = $team->{$key};
            }

            return [
                'index' => $index + 1,
                'employee' => [
                    'fullname'      => $employee->fullname,
                    'employee_id'   => $employee->employee_id,
                    'designation'   => $employee->designation_name,
                    'office_area'   => $employee->office_area,
                    'group_company' => $employee->group_company,
                    'category'      => $team->layer_type,
                    'status'        => $status360($contributor),
                ],
                'kpi' => array_merge(['kpi_status' => (bool) $contributor], $scores),
                'calibrationCheck' => $team->calibrationCheck ?? false,
                'contributorStatus' => $status360($contributor),
                'currentApprover' => null,
                'approval_date' => $contributor
                    ? $this->appService->formatDate($contributor->created_at)
                    : '-',
                'action' => view('components.action-buttons', ['team' => $team, 'isCurrentPeriod' => $isCurrentPeriod, 'isOpen' => in_array((string) $team->employee_id, $openIds, true)])->render(),
            ];
        })->filter()->values();

        return response()->json($data);
    }

    public function initiate(Request $request)
    {
        $user = $this->user;
        $period = $this->appService->appraisalPeriod();
        $id = decrypt($request->id);

        if (!PaScheduleAccess::isOpen($id)) {
            Session::flash('error', "Employee not eligible to create Appraisal $period.");
            return redirect()->route('appraisals-task');
        }

        if (Appraisal::where('employee_id', $id)->where('period', $period)->exists()) {
            Session::flash('error', "Appraisal $period for this employee already exists.");
            return redirect()->route('appraisals-task');
        }

        $achievements = Achievements::where('employee_id', $id)->where('period', $period)->get();

        $step = $request->input('step', 1);

        $approval = ApprovalLayerAppraisal::select('approver_id')->where('employee_id', $id)->where('layer_type', 'manager')->where('layer', 1)->first();

        $employee = EmployeeAppraisal::withTrashed()->where('employee_id', $id)->first();

        $goal = Goal::with(['employee'])->where('employee_id', $id)->where('period', $period)->first();

        $calibrator = ApprovalLayerAppraisal::where('layer', 1)->where('layer_type', 'calibrator')->where('employee_id', $id)->value('approver_id');

        if (!$calibrator) {
            Session::flash('error', "No Layer assigned, please contact admin to assign layer");
            return redirect()->back();
        }

        if ($goal) {
            $goalData = is_array($goal->form_data) ? $goal->form_data : json_decode($goal->form_data, true);
            if ($incomplete = KPIService::incompleteKpiMessage($goal)) {
                Session::flash('error', $incomplete);
                return redirect()->route('appraisals-task');
            }
            $goalData = KPIService::withAchievementTracking($goalData, KPIService::achievementTracking($goal), KPIService::achievementFiles($goal), $goal->period);
        } else {
            Session::flash('error', "Goal for $period are not found.");
            return redirect()->back();
        }

        $firstCalibrator = ApprovalLayerAppraisal::where('layer', 1)->where('layer_type', 'calibrator')->where('employee_id', $id)->value('approver_id');

        // Get form group appraisal
        $formGroupData = $this->appService->formGroupAppraisal($id, 'Appraisal Form');

        $formTypes = $formGroupData['data']['form_names'] ?? [];
        $formDatas = $formGroupData['data']['form_appraisals'] ?? [];

        $filteredFormData = array_filter($formDatas, function($form) use ($formTypes) {
            return in_array($form['name'], $formTypes);
        });

        $ratings = $formGroupData['data']['rating'];

        $filteredFormDatas = [
            'viewCategory' => 'initiate',
            'filteredFormData' => $filteredFormData,
        ];

        $viewAchievement = $employee->group_company == 'Cement' ? true : false;

        $parentLink = __('Appraisal');
        $link = 'Initiate Appraisal';

        // Pass the data to the view
        return view('pages.appraisals-task.initiate', compact('step', 'parentLink', 'link', 'filteredFormDatas', 'formGroupData', 'goal', 'approval', 'goalData', 'user', 'ratings', 'employee', 'achievements', 'viewAchievement'));

    }

    public function approval(Request $request)
    {
        $user = $this->user;
        $period = $this->appService->appraisalPeriod();

        if (!PaScheduleAccess::isOpen($request->id)) {
            return redirect()->route('appraisals-task')->with('error', PaScheduleAccess::closedMessage());
        }

        $step = $request->input('step', 1);

        $approval = ApprovalLayerAppraisal::select('approver_id')->where('employee_id', $request->id)->where('layer', 1)->first();

        $goal = Goal::with(['employee'])->where('employee_id', $request->id)->where('period', $period)->first();

        if ($goal) {
            $goalData = is_array($goal->form_data) ? $goal->form_data : json_decode($goal->form_data, true);
            $employeeForms = $this->employeeAppraisalForms($request->id, $period);
            $goalData = KPIService::withAchievementTracking($goalData, KPIService::achievementTracking($goal, $employeeForms), KPIService::achievementFiles($goal, $employeeForms), $goal->period);
        } else {
            Session::flash('error', "Goals for not found.");
            return redirect()->back();
        }

        // Read the content of the JSON files
        $formGroupData = $this->appService->formGroupAppraisal($request->id, 'Appraisal Form Task');

        $formTypes = $formGroupData['data']['form_names'] ?? [];
        $formDatas = $formGroupData['data']['form_appraisals'] ?? [];


        $filteredFormData = array_filter($formDatas, function($form) use ($formTypes) {
            return in_array($form['name'], $formTypes);
        });

        $filteredFormDatas = [
            'viewCategory' => 'initiate',
            'filteredFormData' => $filteredFormData,
        ];

        $parentLink = __('Appraisal');
        $link = 'Initiate Appraisal';

        // Pass the data to the view
        return view('pages.appraisals-task.approval', compact('step', 'parentLink', 'link', 'filteredFormDatas', 'formGroupData', 'goal', 'approval', 'goalData', 'user'));
    }

    public function review(Request $request)
    {
        $user = $this->user;
        $period = $this->appService->appraisalPeriod();
        $id = decrypt($request->id);

        $type = $request->type;

        if ($this->reviewClosed($id, $type)) {
            return redirect()->route('appraisals-task')->with('error', PaScheduleAccess::closedMessage());
        }

        $step = $request->input('step', 1);

        $goals = Goal::with(['employeeAppraisal'])->where('employee_id', $id)->where('period', $period)->first();

        $achievements = Achievements::where('employee_id', $id)->where('period', $period)->get();


        $contributorCheck = AppraisalContributor::where('employee_id', $id)->where('period', $period)->first();
        $contributorTransaction = AppraisalContributor::where('employee_id', $id)
        ->where('period', $period)
        ->where('created_by', Auth::id())
        ->exists();

        $contributorData = AppraisalContributor::where('employee_id', $id)
        ->where('period', $period)
        ->where('created_by', Auth::id())
        ->first();

        $appraisal = Appraisal::with(['employee', 'approvalRequest' => function($query) use ($period) {
            $query->where('category', 'Appraisal')->where('period', $period);

        }])->where('employee_id', $id)->where('period', $period)->first();

        // if ($contributorData) {
        //     $formData = json_decode($contributorData->form_data, true);
        // } else {
        //     $formData = json_decode($appraisal->form_data, true);
        // }

        if ($contributorData && $contributorData->form_data) {
            $formData = json_decode($contributorData->form_data, true);
        } elseif ($appraisal && $appraisal->form_data) {
            $formData = json_decode($appraisal->form_data, true);
        } else {
            $formData = [
                'formData' => []
            ];
        }


        $approverId = ($type === 'onbehalf')
            ? $appraisal->approvalRequest->current_approval_id
            : Auth::user()->employee_id;

        $appraisalContributor = AppraisalContributor::where('employee_id', $id)->where('contributor_id', $approverId)->where('period', $period)->first();

        $manager = ApprovalLayerAppraisal::where('employee_id', $id)->where('approver_id', $approverId )->where('layer_type', 'manager')->first();

        $approval = ApprovalLayerAppraisal::with('approver')->where('employee_id', $id)->where('approver_id', $approverId )->where('layer_type', '!=', 'calibrator')->first();

        // Peers/subordinate tidak boleh membuka form 360 karyawan di luar
        // assignment Propose 360 (mis. lewat URL langsung).
        if ($approval && in_array($approval->layer_type, ['peers', 'subordinate'], true)
            && Propose360Assignment::excludedFrom360((string) $id)) {
            Session::flash('error', 'This employee is not eligible for 360 review.');
            return redirect()->back();
        }

        // Relasi approver hanya mencari di employees_pa; untuk reviewer yang
        // hanya ada di employees (mis. karyawan baru) nama untuk judul
        // "On Behalf as ..." diambil dari employees. Relasinya sendiri tidak
        // diganti: approver->id (employees_pa.id) dipakai sebagai created_by.
        if ($approval && ! $approval->approver) {
            $approval->approver_fallback_name = Employee::where('employee_id', $approval->approver_id)->value('fullname');
        }

        $achievement = [];
        $goal['actual'] = [];
        $appraisalId = $contributorCheck->appraisal_id ?? null;

        if ($goals) {
            // Achievement tracking: draft review manager ini (kalau sudah mengubah tracking),
            // lalu self appraisal karyawan, fallback ke goal achievement
            $employeeForms = json_decode($appraisal->form_data ?? '[]', true)['formData'] ?? [];
            $reviewerForms = json_decode($appraisalContributor->form_data ?? '[]', true)['formData'] ?? [];
            $trackingForms = KPIService::hasTrackingInput($reviewerForms) ? $reviewerForms : $employeeForms;
            $goalData = KPIService::withAchievementTracking(
                json_decode($goals->form_data, true),
                KPIService::achievementTracking($goals, $trackingForms),
                KPIService::achievementFiles($goals, $trackingForms),
                $goals->period
            );
        } else {
            Session::flash('error', "Goals for not found.");
            return redirect()->back();
        }

        if ($appraisal) {

            $manager = ApprovalLayerAppraisal::where('employee_id', $appraisal->employee_id)->where('approver_id', $approverId )->where('layer_type', 'manager')->first();

            $approval = ApprovalLayerAppraisal::where('employee_id', $appraisal->employee_id)->where('approver_id', $approverId )->where('layer_type', '!=', 'calibrator')->first();

            $appraisalId = $appraisal->id;

            // $achievement = array_filter($formData['formData'], function ($form) {
            //     // return $form['formName'] === 'KPI';
            //     return in_array($form['formName'] ?? '', ['Culture', 'Leadership']);
            // });

            // foreach ($achievement[0] as $key => $formItem) {
            //     if (isset($goalData[$key])) {
            //         $combinedData[$key] = array_merge($formItem, $goalData[$key]);
            //     } else {
            //         $combinedData[$key] = $formItem;
            //     }
            // }

            $achievement = array_values(array_filter(
                $formData['formData'] ?? [],
                fn ($form) => in_array($form['formName'] ?? '', ['Culture', 'Leadership'])
            ));

            if (empty($achievement)) {
                $achievement = [];
            } else {
                foreach ($achievement[0] as $key => $formItem) {
                    if (isset($goalData[$key])) {
                        $combinedData[$key] = array_merge($formItem, $goalData[$key]);
                    } else {
                        $combinedData[$key] = $formItem;
                    }
                }
            }


            foreach ($formData['formData'] as &$form) {
                if ($form['formName'] === 'Culture') {
                    foreach ($form as $key => &$value) {
                        if (is_numeric($key)) {
                            $scores = [];
                            foreach ($value as $score) {
                                $scores[] = $score['score'];
                            }
                            $value = ['score' => $scores];
                        }
                    }
                }
                if ($form['formName'] === 'Leadership') {
                    foreach ($form as $key => &$value) {
                        if (is_numeric($key)) {
                            $scores = [];
                            foreach ($value as $score) {
                                $scores[] = $score['score'];
                            }
                            $value = ['score' => $scores];
                        }
                    }
                }
                if ($form['formName'] === 'Technical') {
                    foreach ($form as $key => &$value) {
                        if (is_numeric($key)) {
                            $scores = [];
                            foreach ($value as $score) {
                                $scores[] = $score['score'];
                            }
                            $value = ['score' => $scores];
                        }
                    }
                }
            }
        }

        if($appraisalContributor){

            $formData = json_decode($appraisalContributor->form_data, true);


            foreach ($formData['formData'] as &$form) {
                if ($form['formName'] === 'Culture') {
                    foreach ($form as $key => &$value) {
                        if (is_numeric($key)) {
                            $scores = [];
                            foreach ($value as $score) {
                                $scores[] = $score['score'];
                            }
                            $value = ['score' => $scores];
                        }
                    }
                }
                if ($form['formName'] === 'Leadership') {
                    foreach ($form as $key => &$value) {
                        if (is_numeric($key)) {
                            $scores = [];
                            foreach ($value as $score) {
                                $scores[] = $score['score'];
                            }
                            $value = ['score' => $scores];
                        }
                    }
                }
                if ($form['formName'] === 'Technical') {
                    foreach ($form as $key => &$value) {
                        if (is_numeric($key)) {
                            $scores = [];
                            foreach ($value as $score) {
                                $scores[] = $score['score'];
                            }
                            $value = ['score' => $scores];
                        }
                    }
                }
            }
        }

        $form_name = $manager ? 'Appraisal Form Review' : 'Appraisal Form 360' ;

        $formGroupData = $this->appService->formGroupAppraisal($id, $form_name);


        $formTypes = $formGroupData['data']['form_names'] ?? [];
        $formDatas = $formGroupData['data']['form_appraisals'] ?? [];

        $filteredFormData = array_filter($formDatas, function($form) use ($formTypes) {
            return in_array($form['name'], $formTypes);
        });

        // Merge the scores
        if ($appraisal || $appraisalContributor) {
            $filteredFormData = $this->appService->mergeScores($formData, $filteredFormData);
        }

        $filteredFormDatas = [
            'viewCategory' => 'Review',
            'filteredFormData' => $filteredFormData,
        ];

        $ratings = $formGroupData['data']['rating'];

        $employee = EmployeeAppraisal::withTrashed()->where('employee_id', $id)->first();

        $viewAchievement = $employee->group_company == 'Cement' ? true : false;

        // Manager (termasuk admin on behalf yang bertindak sebagai manager) boleh mengubah achievement tracking
        $editableAchievement = optional($approval)->layer_type === 'manager';

        $parentLink = __('Appraisal');
        $link = 'Review Appraisal';

        // Pass the data to the view
        return view('pages.appraisals-task.review', compact('step', 'parentLink', 'link', 'filteredFormDatas', 'formGroupData', 'goal', 'goals', 'approval', 'goalData', 'user', 'achievement', 'appraisalId', 'ratings', 'appraisal', 'type', 'achievements', 'viewAchievement', 'contributorTransaction', 'editableAchievement'));

    }

    public function revoke(Request $request)
    {
        $actor   = Auth::user();
        $period  = $this->appService->appraisalPeriod();
        $empId   = decrypt($request->id);
        $reason  = $request->input('reason') ?? '-';

        $employee = EmployeeAppraisal::withTrashed()->where('employee_id', $empId)->first();
        if (! $employee) {
            return $request->ajax()
                ? response()->json(['ok'=>false,'message'=>'Employee tidak ditemukan.'], 404)
                : back()->with('error','Employee tidak ditemukan.');
        }

        try {
            DB::beginTransaction();

            $appraisal = Appraisal::where('employee_id', $empId)
                ->where('period', $period)
                ->lockForUpdate()
                ->first();

            $approvalReq = ApprovalRequest::where('employee_id', $empId)
                ->where('period', $period)
                ->where('category', 'Appraisal')
                ->lockForUpdate()
                ->first();

            if ($approvalReq) {
                $this->writeApprovalLog([
                    'module'              => 'approval_request',
                    'loggable_id'         => (string) $approvalReq->form_id,
                    'loggable_type'       => ApprovalRequest::class,
                    'approval_request_id' => $approvalReq->id,
                    'actor_employee_id'   => (string) ($actor->employee_id ?? ''),
                    'actor_role'          => optional($actor->roles->first())->name,
                    'action'              => 'REVOKE',
                    'status_from'         => (string) ($approvalReq->status ?? 'Unknown'),
                    'status_to'           => 'Revoked',
                    'flow_id'             => $approvalReq->approval_flow_id,
                    'step_from'           => (int) ($approvalReq->current_step ?? 0),
                    'step_to'             => (int) ($approvalReq->current_step ?? 0),
                    'approver_from'       => (string) ($approvalReq->current_approval_id ?? ''),
                    'approver_to'         => (string) ($approvalReq->current_approval_id ?? ''),
                    'comments'            => $reason,
                    'meta'                => [
                        'period'      => $period,
                        'employee_id' => $empId,
                        'category'    => 'Appraisal',
                    ],
                ]);
            }

            AppraisalContributor::where('employee_id', $empId)
                ->where('period', $period)
                ->delete();

            if ($approvalReq) {
                $approvalReq->update([
                    'updated_by' => Auth::id(),
                    'updated_at' => now(),
                ]);
                $approvalReq->delete();
            }

            if ($appraisal) {
                $appraisal->delete();
            }

            DB::commit();

            // ===== AJAX response tanpa refresh =====
            if ($request->ajax()) {
                return response()->json([
                    'ok'           => true,
                    'message'      => 'Appraisal revoked successfully.',
                    'employee_id'  => $empId,
                    'row_key'      => $empId, // pakai untuk selector row
                ]);
            }

            return back()->with('success', 'Appraisal revoked successfully.');
        } catch (\Throwable $e) {
            DB::rollBack();
            report($e);

            if ($request->ajax()) {
                return response()->json([
                    'ok'      => false,
                    'message' => 'Revoke failed: '.$e->getMessage(),
                ], 500);
            }
            return back()->with('error', 'Revoke failed: '.$e->getMessage());
        }
    }


    private function writeApprovalLog(array $payload): void
    {
        // 1) File log
        Log::channel('audit')->info('AUDIT', $payload);

        // 2) DB insert (adaptif)
        $now      = now();
        $action   = strtoupper((string)($payload['action'] ?? 'UNKNOWN'));
        $comments = $payload['comments'] ?? null;
        $actorEmp = (string)($payload['actor_employee_id'] ?? '');
        $metaJson = empty($payload['meta']) ? null : json_encode($payload['meta'], JSON_UNESCAPED_UNICODE);

        try {
            $logs = DB::table('approval_logs')->insert([
                'approval_request_id' => $payload['approval_request_id'] ?? null,
                'actor_employee_id'   => $actorEmp,
                'action'              => $action,
                'comments'            => $comments,
                'acted_at'            => $now,
                'module'              => $payload['module'] ?? 'approval_request',
                'loggable_id'         => $payload['loggable_id'] ?? null,
                'loggable_type'       => $payload['loggable_type'] ?? null,
                'flow_id'             => $payload['flow_id'] ?? null,
                'step_from'           => $payload['step_from'] ?? null,
                'step_to'             => $payload['step_to'] ?? null,
                'status_from'         => $payload['status_from'] ?? null,
                'status_to'           => $payload['status_to'] ?? null,
                'approver_from'       => $payload['approver_from'] ?? null,
                'approver_to'         => $payload['approver_to'] ?? null,
                'actor_role'          => $payload['actor_role'] ?? null,
                'meta_json'           => $metaJson,
                'created_at'          => $now,
                'updated_at'          => $now,
            ]);

            // avoid dd() in production; log the result instead so execution continues
            Log::channel('audit')->info('AUDIT_DB_INSERT', ['insert_result' => $logs, 'payload' => $payload]);
            return;

        } catch (\Throwable $e) {
            Log::channel('audit')->error('AUDIT_DB_WRITE_FAILED', [
                'error' => $e->getMessage(),
                'payload' => $payload,
            ]);
        }
    }

    public function detail(Request $request)
    {
        try {
            $user = Auth::user()->employee_id;
            $filterYear = $request->year;
            
            $contributorId = decrypt($request->id);

            $isCurrentPeriod = !$filterYear || $filterYear == $this->appService->appraisalPeriod();

            $datasQuery = AppraisalContributor::with(['employee', 'goal' => function($query) use ($isCurrentPeriod, $filterYear) {
                if (!$isCurrentPeriod) {
                    $query->where('period', $filterYear);
                } else {
                    $query->where('period', $this->period);
                }
            }])->where('id', $contributorId);

            $datas = $datasQuery->get();

            // Task Box detail hanya untuk form yang ditulis user ini sendiri.
            // Form 360 orang lain (termasuk yang diberikan kepada dirinya atau
            // timnya) tidak boleh dibuka lewat link ini.
            if ($datas->isEmpty() || (string) $datas->first()->contributor_id !== (string) $user) {
                return redirect('appraisals-task')->with('error', 'Appraisal not found');
            }

            $formattedData = $datas->map(function($item) {
                $item->formatted_created_at = $this->appService->formatDate($item->created_at);

                $item->formatted_updated_at = $this->appService->formatDate($item->updated_at);

                return $item;
            });

            $data = [];
            foreach ($formattedData as $request) {
                $dataItem = new stdClass();
                $dataItem->request = $request;
                $dataItem->name = $request->name;
                $dataItem->goal = $request->goal;
                $data[] = $dataItem;
            }

            $goalData = $datas->isNotEmpty() ? json_decode($datas->first()->goal->form_data, true) : [];
            $appraisalData = $datas->isNotEmpty() ? json_decode($datas->first()->form_data, true) : [];

            $achievements = Achievements::where('employee_id', $datasQuery->first()->employee_id)->where('period', 2026)->get();
            $viewAchievement = $datasQuery->first()->employee->group_company == 'Cement' ? true : false;

            if ($filterYear && $filterYear != '') {
                $period = $filterYear;
            } else if (!Empty($appraisalData)) {
                $period = $datas->first()->period;
            } else {
                $period = $this->appService->appraisalPeriod();
            }

            $employeeData = $datas->first()->employee;

            // Setelah data digabungkan, gunakan combineFormData untuk setiap jenis kontributor

            $formGroupData = $this->appService->formGroupAppraisal($employeeData->employee_id, 'Appraisal Form');

            if (!$formGroupData) {
                $appraisalForm = ['data' => ['formData' => []]];
            } else {
                $appraisalForm = $formGroupData;
            }

            $cultureData = $this->getDataByName($appraisalForm['data']['form_appraisals'], 'Culture') ?? [];
            $leadershipData = $this->getDataByName($appraisalForm['data']['form_appraisals'], 'Leadership') ?? [];
            $technicalData = $this->getDataByName($appraisalForm['data']['form_appraisals'], 'Technical') ?? [];

            $formData = $this->appService->combineFormData($appraisalData, $goalData, 'employee', $employeeData, $period);

            if (isset($formData['totalKpiScore'])) {
                $appraisalData['kpiScore'] = round($formData['totalKpiScore'], 2);
                $appraisalData['cultureScore'] = round($formData['totalCultureScore'], 2);
                $appraisalData['leadershipScore'] = round($formData['totalLeadershipScore'], 2);
                $appraisalData['technicalScore'] = round($formData['totalTechnicalScore'], 2);
            }

            foreach ($formData['formData'] as &$form) {
                if ($form['formName'] === 'Leadership') {
                    foreach ($leadershipData as $index => $leadershipItem) {
                        foreach ($leadershipItem['items'] as $itemIndex => $item) {
                            if (isset($form[$index][$itemIndex])) {
                                $form[$index][$itemIndex] = [
                                    'formItem' => $item,
                                    'score' => $form[$index][$itemIndex]['score']
                                ];
                            }
                        }
                        $form[$index]['title'] = $leadershipItem['title'];
                    }
                }
                if ($form['formName'] === 'Technical') {
                    foreach ($technicalData as $index => $technicalItem) {
                        foreach ($technicalItem['items'] as $itemIndex => $item) {
                            if (isset($form[$index][$itemIndex])) {
                                $form[$index][$itemIndex] = [
                                    'formItem' => $item,
                                    'score' => $form[$index][$itemIndex]['score']
                                ];
                            }
                        }
                        $form[$index]['title'] = $technicalItem['title'];
                    }
                }
                if ($form['formName'] === 'Culture') {
                    foreach ($cultureData as $index => $cultureItem) {
                        foreach ($cultureItem['items'] as $itemIndex => $item) {
                            if (isset($form[$index][$itemIndex])) {
                                $form[$index][$itemIndex] = [
                                    'formItem' => $item,
                                    'score' => $form[$index][$itemIndex]['score']
                                ];
                            }
                        }
                        $form[$index]['title'] = $cultureItem['title'];
                    }
                }
            }

            $path = base_path('resources/goal.json');
            if (!File::exists($path)) {
                $options = ['UoM' => [], 'Type' => []];
            } else {
                $options = json_decode(File::get($path), true);
            }

            $uomOption = $options['UoM'] ?? [];
            $typeOption = $options['Type'] ?? [];

            $parentLink = __('Appraisal');
            $link = __('Details');

            $employee = EmployeeAppraisal::where('employee_id', $user)->first();
            if (!$employee) {
                $access_menu = ['goals' => null];
            } else {
                $access_menu = json_decode($employee->access_menu, true);
            }
            $goals = $access_menu['goals'] ?? null;

            $selectYear = ApprovalRequest::where('employee_id', $user)->where('category', $this->category)->select('created_at')->get();
            $selectYear->transform(function ($req) {
                $req->year = Carbon::parse($req->created_at)->format('Y');
                return $req;
            });

            // Tracking achievement bulanan untuk kartu KPI, sama sumbernya dengan
            // My Appraisal dan popup detail On Behalf (pages.onbehalfs.partials.kpi-cards).
            $contributorGoal = $datas->first()->goal;
            $kpiTracking = $contributorGoal ? KPIService::achievementTracking($contributorGoal, $appraisalData['formData'] ?? []) : [];
            $kpiFiles = $contributorGoal ? KPIService::achievementFiles($contributorGoal, $appraisalData['formData'] ?? []) : [];

            return view('pages.appraisals-task.detail', compact('datas', 'link', 'parentLink', 'formData', 'uomOption', 'typeOption', 'goals', 'selectYear', 'appraisalData', 'achievements', 'viewAchievement', 'kpiTracking', 'kpiFiles'));

        } catch (Exception $e) {
            Log::error('Error in index method: ' . $e->getMessage());
            return redirect('appraisals-task')->with('error', 'Appraisal not found');
            // Return empty data to be consumed in the Blade template
        }
    }

    private function getDataByName($data, $name) {
        foreach ($data as $item) {
            if ($item['name'] === $name) {
                return $item['data'];
            }
        }
        return null;
    }

    public function storeInitiate(Request $request)
    {
        $submit_type = $request->submit_type == 'submit_draft' ? 'Draft' : 'Approved';
        $messages = $request->submit_type == 'submit_draft' ? 'Draft saved successfully.' : 'Appraisal submitted successfully.';
        $period = $this->appService->appraisalPeriod();

        // Validate the request data
        $validatedData = $request->validate([
            'form_group_id' => 'required|string',
            'employee_id' => 'required|string|size:11',
            'approver_id' => 'required|string|size:11',
            'formGroupName' => 'required|string|min:5|max:100',
            'formData' => 'required|array',
            'attachment'    => 'nullable|array',
            'attachment.*'  => AppraisalUploadLimit::forUploader()->fileRule(),
            ...KPIService::MONTHLY_FILE_RULES,
        ], [...KPIService::MONTHLY_FILE_MESSAGES, ...AppraisalUploadLimit::FILE_MESSAGES], AppraisalUploadLimit::fileAttributes($request));

        AppraisalUploadLimit::forUploader()->validate($request);

        if (!PaScheduleAccess::isOpen($validatedData['employee_id'])) {
            return $this->storeResponse($request, url('appraisals-task'), '', new DomainException(PaScheduleAccess::closedMessage()));
        }

        // Cegah appraisal ganda: initiate hanya kalau karyawan belum punya appraisal di periode ini
        if (Appraisal::where('employee_id', $validatedData['employee_id'])->where('period', $period)->exists()) {
            return $this->storeResponse($request, url('appraisals-task'), '', new DomainException("Appraisal $period for this employee already exists."));
        }

        DB::beginTransaction(); // Start the database transaction

        try {
            $contributorData = ApprovalLayerAppraisal::select('approver_id', 'layer_type')->where('approver_id', Auth::user()->employee_id)->where('layer_type', 'manager')->where('employee_id', $validatedData['employee_id'])->first();

            if (!$contributorData) {
                throw new DomainException('No manager layer found for this employee.');
            }

            // Extract formGroupName
            $formGroupName = $validatedData['formGroupName'];
            $formData = $validatedData['formData'];

            // Create the array structure
            $datas = [
                'formGroupName' => $formGroupName,
                'formData' => $formData,
            ];

            $goals = Goal::with(['employee'])->where('employee_id', $validatedData['employee_id'])->where('period', $period)->first();

            if (!$goals) {
                throw new DomainException("No goals found for this period ($period).");
            }

            if ($incomplete = KPIService::incompleteKpiMessage($goals)) {
                throw new DomainException($incomplete);
            }

            // Achievement KPI dari tracking bulanan yang diisi manager (default goal achievement), file dasar dari goal achievement
            $tracking = KPIService::achievementTracking($goals, $formData);
            $achFiles = KPIService::monthlyAchievementFiles($request, $goals, [], $tracking, $validatedData['employee_id'], $period);
            $datas['formData'] = KPIService::applyAchievementTracking($datas['formData'], $goals, $tracking, $achFiles);

            $goalData = json_decode($goals->form_data, true);

            $firstCalibrator = ApprovalLayerAppraisal::where('layer', 1)->where('layer_type', 'calibrator')->where('employee_id', $validatedData['employee_id'])->value('approver_id');

            $timestamp  = Carbon::now()->format('His');
            $baseDir    = 'files/docs_pa';                       // di disk 'public'
            Storage::disk('public')->makeDirectory($baseDir);       // idempotent

            $paths = [];
            $files = $request->file('attachment', []);

            foreach ($files as $i => $file) {
                if (!($file instanceof UploadedFile)) continue;
                $origName = $file->getClientOriginalName();
                $baseName = pathinfo($origName, PATHINFO_FILENAME);
                $clean = preg_replace('/[^\pL0-9 _.-]+/u', '', $baseName); // buang char aneh
                $clean = trim(preg_replace('/\s+/', ' ', $clean));         // rapikan spasi
                $clean = str_replace(' ', '_', mb_substr($clean, 0, 80));  // ganti spasi -> underscore
                $ext      = strtolower($file->getClientOriginalExtension() ?: $file->extension());
                $safeExt  = $ext ?: 'bin';
                $filename = "{$clean}_{$period}_{$timestamp}_" . str_pad($i+1, 2, '0', STR_PAD_LEFT) . ".{$safeExt}";

                Storage::disk('public')->putFileAs($baseDir, $file, $filename);

                // Simpan path web (akses via /storage)
                $paths[] = "storage/{$baseDir}/{$filename}";
            }

                // Create a new Appraisal instance and save the data
                $appraisal = new Appraisal;
                $appraisal->id = Str::uuid();
                $appraisal->goals_id = $goals->id;
                $appraisal->employee_id = $validatedData['employee_id'];
                $appraisal->form_group_id = $validatedData['form_group_id'];
                $appraisal->category = $this->category;
                $appraisal->form_data = json_encode($datas); // Store the form data as JSON
                $appraisal->form_status = $submit_type;
                $appraisal->period = $period;
                $appraisal->file = empty($paths) ? null : json_encode($paths);
                $appraisal->created_by = Auth::user()->id;

                if (!$appraisal->save()) {
                    throw new Exception('Failed to save appraisal data.');
                }

                // Review 360 yang sudah diisi sebelum appraisal ini dibuat ikut ditautkan
                AppraisalContributor::relinkOrphans($validatedData['employee_id'], $period, $appraisal->id);

                // dd($datas, $goalData, $contributorData->layer_type, $goals->employee, $period);

                $formDatas = $this->appService->combineFormData($datas, $goalData, $contributorData->layer_type, $goals->employee, $period);


                $contributor = AppraisalContributor::create([
                    'appraisal_id' => $appraisal->id,
                    'employee_id' => $validatedData['employee_id'],
                    'contributor_id' => $contributorData->approver_id,
                    'contributor_type' => $contributorData->layer_type,
                    // Add additional data here
                    'form_data' => json_encode($datas),
                    'rating' => $formDatas['contributorRating'] ?? null,
                    'status' => $submit_type,
                    'period' => $period,
                    'created_by' => Auth::user()->id
                ]);

                if (!$contributor) {
                    throw new Exception('Failed to create appraisal contributor.');
                }

                $snapshot =  new ApprovalSnapshots;
                $snapshot->id = Str::uuid();
                $snapshot->form_id = $appraisal->id;
                $snapshot->form_data = json_encode($datas);
                $snapshot->employee_id = $validatedData['employee_id'];
                $snapshot->created_by = Auth::user()->id;

                if (!$snapshot->save()) {
                    throw new Exception('Failed to save approval snapshot.');
                }

                $approval = new ApprovalRequest();
                $approval->form_id = $appraisal->id;
                $approval->category = $this->category;
                $approval->period = $period;
                $approval->employee_id = $validatedData['employee_id'];
                $approval->current_approval_id = $validatedData['approver_id'];
                $approval->created_by = Auth::user()->id;
                $approval->status = $submit_type != 'Approved' ? 'Pending' : 'Approved';
                // Set other attributes as needed
                if (!$approval->save()) {
                    throw new Exception('Failed to save approval request.');
                }

                if ($submit_type === 'Approved') {
                    $calibration = new Calibration();
                    $calibration->id_calibration_group = $this->calibrationGroupId($period);
                    $calibration->appraisal_id = $appraisal->id;
                    $calibration->employee_id = $validatedData['employee_id'];
                    $calibration->approver_id = $firstCalibrator;
                    $calibration->period = $period;
                    $calibration->created_by = Auth::user()->id;

                    if (!$calibration->save()) {
                        throw new Exception('Failed to save calibration.');
                    }
                }

                DB::commit(); // Commit the transaction

                // Return a response, such as a redirect or a JSON response
                return $this->storeResponse($request, url('appraisals-task'), $messages);

        } catch (ValidationException $e) {
            // Dilempar ulang: Laravel otomatis balas 422 JSON (fetch) atau redirect back + errors (form biasa)
            DB::rollBack();
            throw $e;
        } catch (Exception $e) {
            DB::rollBack(); // Rollback the transaction in case of an error
            Log::error('Error in storeInitiate method: ' . $e->getMessage());
            return $this->storeResponse($request, url('appraisals-task'), 'An error occurred while saving the appraisal.', $e);
        }
    }

    public function storeReview(Request $request)
    {
        $type = $request->type;
        $redirectUrl = $type === 'onbehalf' ? route('onbehalf', ['category' => 'Appraisal']) : url('appraisals-task');
        $filesToDelete = [];

        try {

            $period = $this->appService->appraisalPeriod();
            $submit_status = $request->submit_type == 'submit_draft' ? 'Draft' : 'Approved';
            $messages = $request->submit_type == 'submit_draft' ? 'Draft saved successfully.' : 'Appraisal submitted successfully.';

            $onbehalfMessages = $type === 'onbehalf' ? 'Approved by admin ' . Auth::user()->id : null;

            // Validate the request data
            $validatedData = $request->validate([
                'employee_id' => 'required|string|size:11',
                'approver_id' => 'required|string|size:11',
                'formGroupName' => 'required|string|min:5|max:100',
                'formData' => 'required|array',
                'attachment'    => 'nullable|array',
                'attachment.*'  => AppraisalUploadLimit::forUploader()->fileRule(),
                ...KPIService::MONTHLY_FILE_RULES,
            ], [...KPIService::MONTHLY_FILE_MESSAGES, ...AppraisalUploadLimit::FILE_MESSAGES], AppraisalUploadLimit::fileAttributes($request));

            if ($this->reviewClosed($validatedData['employee_id'], $type)) {
                return $this->storeResponse($request, $redirectUrl, '', new DomainException(PaScheduleAccess::closedMessage()));
            }

            DB::beginTransaction(); // Start the database transaction

            $contributorData = ApprovalLayerAppraisal::select('approver_id', 'layer_type')
                ->where('approver_id', $validatedData['approver_id'])
                ->where('layer_type', '!=', 'calibrator')
                ->where('employee_id', $validatedData['employee_id'])
                ->first();

            $goals = Goal::with(['employee'])
                ->where('employee_id', $validatedData['employee_id'])
                ->where('period', $period)
                ->first();

            $goalData = json_decode($goals->form_data, true);

            // Extract formGroupName
            $formGroupName = $validatedData['formGroupName'];
            $formData = $validatedData['formData'];

            // Create the array structure
            $datas = [
                'formGroupName' => $formGroupName,
                'formData' => $formData,
            ];

            // Achievement KPI + file bulanan. Default mengikuti self appraisal karyawan (fallback goal achievement).
            // Manager (termasuk on behalf) boleh mengubah tracking: nilai dari request dipakai, file dasar dari
            // draft manager ini atau self appraisal karyawan.
            // File wajib ikut: form_data appraisal karyawan ditimpa $datas saat masuk kalibrasi.
            $employeeForms = $this->employeeAppraisalForms($validatedData['employee_id'], $period);

            if ($contributorData->layer_type === 'manager' && KPIService::hasTrackingInput($formData)) {
                $reviewerForms = json_decode(AppraisalContributor::where('employee_id', $validatedData['employee_id'])
                    ->where('contributor_id', $contributorData->approver_id)
                    ->where('period', $period)
                    ->value('form_data') ?? '[]', true)['formData'] ?? [];
                $savedForms = KPIService::hasTrackingInput($reviewerForms) ? $reviewerForms : $employeeForms;

                $tracking = KPIService::achievementTracking($goals, $formData);
                $achFiles = KPIService::monthlyAchievementFiles($request, $goals, $savedForms, $tracking, $validatedData['employee_id'], $period);
            } else {
                $tracking = KPIService::achievementTracking($goals, $employeeForms);
                $achFiles = KPIService::achievementFiles($goals, $employeeForms);
            }

            $datas['formData'] = KPIService::applyAchievementTracking($datas['formData'], $goals, $tracking, $achFiles);

            $formDatas = $this->appService->combineFormData($datas, $goalData, $contributorData->layer_type, $goals->employee, $period);

            $firstCalibrator = ApprovalLayerAppraisal::where('layer', 1)
                ->where('layer_type', 'calibrator')
                ->where('employee_id', $validatedData['employee_id'])
                ->value('approver_id');

            // appraisal_id selalu dari appraisal aktif karyawan, bukan dari request: form review bisa
            // membawa id kosong/lama (appraisal dihapus lalu di-initiate ulang). Dulu id kosong diganti
            // UUID acak sehingga review 360 tidak tertaut ke appraisal mana pun dan tidak muncul di report.
            $appraisalId = Appraisal::where('employee_id', $validatedData['employee_id'])
                ->where('period', $period)
                ->value('id');

            $is360 = in_array($contributorData->layer_type, ['peers', 'subordinate'], true);

            if (!$appraisalId && !$is360) {
                throw new DomainException("Appraisal for this employee has not been initiated for period $period yet.");
            }

            if ($appraisalId) {
                AppraisalContributor::relinkOrphans($validatedData['employee_id'], $period, $appraisalId);
            } else {
                // Review 360 boleh diisi sebelum karyawan memulai PA. Disimpan dengan appraisal_id
                // sementara (UUID yang tidak ada di tabel appraisals); relinkOrphans menautkannya ke
                // appraisal karyawan saat PA dibuat. Draft yang sudah ada dipakai ulang id-nya supaya
                // submit berikutnya meng-update baris yang sama, bukan membuat baris baru.
                $appraisalId = AppraisalContributor::where('employee_id', $validatedData['employee_id'])
                    ->where('contributor_id', $contributorData->approver_id)
                    ->where('period', $period)
                    ->value('appraisal_id') ?? (string) Str::uuid();
            }

            // Simpan atau update AppraisalContributor
            AppraisalContributor::updateOrCreate(
                [
                    'appraisal_id' => $appraisalId,
                    'employee_id' => $validatedData['employee_id'],
                    'contributor_id' => $contributorData->approver_id,
                    'period' => $period,
                ],
                [
                    'contributor_type' => $contributorData->layer_type,
                    'form_data' => json_encode($datas),
                    'rating' => $formDatas['contributorRating'],
                    'status' => $submit_status,
                    'created_by' => $request->userid
                ]
            );

            // Simpan ApprovalSnapshot menggunakan appraisalId yang pasti
            $snapshot = new ApprovalSnapshots();
            $snapshot->id = Str::uuid();
            $snapshot->form_id = $appraisalId;
            $snapshot->form_data = json_encode($datas);
            $snapshot->employee_id = $validatedData['employee_id'];
            $snapshot->created_by = $request->userid;
            $snapshot->save();

            if ($contributorData->layer_type == 'manager') {
                $nextLayer = ApprovalLayerAppraisal::where('approver_id', $validatedData['approver_id'])
                    ->where('layer_type', 'manager')
                    ->where('employee_id', $validatedData['employee_id'])
                    ->max('layer');

                // Find approver_id for the next layer
                $nextApprover = ApprovalLayerAppraisal::where('layer', $nextLayer + 1)
                    ->where('layer_type', 'manager')
                    ->where('employee_id', $validatedData['employee_id'])
                    ->value('approver_id');

                if (!$nextApprover) {
                    $approver = $validatedData['approver_id'];
                    $statusRequest = 'Approved';
                    $statusForm = 'Approved';
                } else {
                    $approver = $nextApprover;
                    $statusRequest = 'Pending';
                    $statusForm = 'Submitted';
                }

                $appraisal = Appraisal::where('id', $appraisalId)->first();

                $existingRaw  = $appraisal->file;
                $existingList = is_array($existingRaw) ? $existingRaw : (json_decode($existingRaw, true) ?: ($existingRaw ? [$existingRaw] : []));
                $kept = $request['keep_files'] ?? [];      // bentuk "storage/files/appraisals/xxx.ext"
                $kept = array_values(array_filter($kept, fn($p) => is_string($p) && $p !== ''));

                // File yang TIDAK di-keep; dihapus fisik setelah commit supaya kalau gagal/rollback
                // record lama tidak menunjuk ke file yang sudah hilang
                $filesToDelete = array_values(array_diff($existingList, $kept));

                // Lanjutkan proses update file, validasi, dll...
                $timestamp  = Carbon::now()->format('His');
                $baseDir    = 'files/docs_pa';                       // di disk 'public'
                Storage::disk('public')->makeDirectory($baseDir);       // idempotent

                $paths = [];
                $filesInput = $request->file('attachment', []);

                $files = [];
                if ($filesInput instanceof UploadedFile) {
                    $files = [$filesInput];
                } elseif (is_array($filesInput)) {
                    $files = array_values(array_filter($filesInput, fn($f) => $f instanceof UploadedFile));
                }

                AppraisalUploadLimit::forUploader()->validate($request, $kept);

                $startIdx = count($kept);
                foreach ($files as $i => $file) {
                    if (!($file instanceof UploadedFile)) continue;
                    $origName = $file->getClientOriginalName();
                    $baseName = pathinfo($origName, PATHINFO_FILENAME);
                    $clean = preg_replace('/[^\pL0-9 _.-]+/u', '', $baseName); // buang char aneh
                    $clean = trim(preg_replace('/\s+/', ' ', $clean));         // rapikan spasi
                    $clean = str_replace(' ', '_', mb_substr($clean, 0, 80));  // ganti spasi -> underscore
                    $ext      = strtolower($file->getClientOriginalExtension() ?: $file->extension());
                    $seq = str_pad($startIdx + $i + 1, 2, '0', STR_PAD_LEFT);
                    $safeExt  = $ext ?: 'bin';
                    $filename = "{$clean}_{$period}_{$timestamp}_{$seq}.{$safeExt}";

                    Storage::disk('public')->putFileAs($baseDir, $file, $filename);

                    // Simpan path web (akses via /storage)
                    $paths[] = "storage/{$baseDir}/{$filename}";
                }

                $finalPaths = array_values(array_merge($kept, $paths));


                if ($submit_status === 'Approved') {
                    $calibrationGroupID = $this->calibrationGroupId($period);

                    $calibration = Calibration::updateOrCreate(
                        [
                            'id_calibration_group' => $calibrationGroupID,
                            'appraisal_id' => $appraisalId,
                            'employee_id' => $validatedData['employee_id'],
                            'approver_id' => $firstCalibrator,
                            'period' => $period,
                        ],
                        [
                            'created_by' => $request->userid,
                        ]
                    );

                    if ($calibration) {

                        $appraisal->update([
                            'form_data' => json_encode($datas),
                            'form_status' => $statusForm,
                            'updated_by' => $request->userid,
                            'file' => empty($finalPaths) ? null : json_encode($finalPaths),
                        ]);

                        ApprovalRequest::where('form_id', $calibration->appraisal_id)
                            ->update([
                                'current_approval_id' => $approver,
                                'status' => $statusRequest,
                                'updated_by' => $request->userid,
                                'messages' => $onbehalfMessages,
                            ]);

                        Approval::updateOrCreate(
                            [
                                'request_id' => ApprovalRequest::where('form_id', $calibration->appraisal_id)->value('id'),
                                'approver_id' => $validatedData['approver_id'],
                            ],
                            [
                                'created_by' => $request->userid,
                                'status' => 'Approved',
                            ]
                        );
                    }
                } else {

                        $appraisal->update([
                            'updated_by' => $request->userid,
                            'file' => empty($finalPaths) ? null : json_encode($finalPaths),
                        ]);
                }

            }

            DB::commit(); // Commit the transaction

            foreach ($filesToDelete as $webPath) {
                $diskPath = Str::after($webPath, 'storage/'); // "files/appraisals/xxx.ext"
                if ($diskPath && Storage::disk('public')->exists($diskPath)) {
                    Storage::disk('public')->delete($diskPath);
                }
            }

            return $this->storeResponse($request, $redirectUrl, $messages);

        } catch (ValidationException $e) {
            // Dilempar ulang: Laravel otomatis balas 422 JSON (fetch) atau redirect back + errors (form biasa)
            DB::rollBack();
            throw $e;
        } catch (Exception $e) {
            DB::rollBack(); // Rollback the transaction in case of an error
            Log::error('Error in storeReview method: ' . $e->getMessage());
            return $this->storeResponse($request, $redirectUrl, 'An error occurred while submitting the appraisal.', $e);
        }
    }

    /**
     * Label approver saat ini per karyawan untuk popover status Task Box, format sama dengan
     * On Behalf Appraisal: "Manager L{layer} : Nama (ID)", atau karyawan itu sendiri kalau di-sendback.
     *
     * Batch: 3 query untuk seluruh tabel (request, nama approver, layer), bukan per baris.
     *
     * @param  \Illuminate\Support\Collection  $teams  baris ApprovalLayerAppraisal dengan relasi employee ter-load
     * @return array<string, string> employee_id => label
     */
    private function currentApproverLabels($teams, $period): array
    {
        $employeeNames = $teams->filter(fn ($t) => $t->employee)->pluck('employee.fullname', 'employee_id');
        if ($employeeNames->isEmpty()) return [];

        $employeeIds = $employeeNames->keys();

        $requests = ApprovalRequest::with('manager:id,employee_id,fullname')
            ->where('category', 'Appraisal')
            ->where('period', $period)
            ->whereIn('employee_id', $employeeIds)
            ->get(['id', 'employee_id', 'current_approval_id', 'sendback_to']);

        $layers = ApprovalLayerAppraisal::whereIn('employee_id', $employeeIds)
            ->where('layer_type', 'manager')
            ->get(['employee_id', 'approver_id', 'layer'])
            ->mapWithKeys(fn ($l) => [$l->employee_id . '|' . $l->approver_id => $l->layer]);

        $labels = [];
        foreach ($requests as $req) {
            $employeeId = $req->employee_id;

            if ($req->sendback_to && $req->sendback_to == $employeeId) {
                $labels[$employeeId] = "{$employeeNames[$employeeId]} ({$employeeId})";
                continue;
            }

            $name = optional($req->manager)->fullname . " ({$req->current_approval_id})";
            $layer = $layers[$employeeId . '|' . $req->current_approval_id] ?? null;
            $labels[$employeeId] = $layer ? "Manager L{$layer} : {$name}" : $name;
        }

        return $labels;
    }

    /**
     * Master calibration periode tsb; hanya dibutuhkan saat submit (draft belum masuk kalibrasi).
     */
    private function calibrationGroupId($period)
    {
        $groupId = MasterCalibration::where('period', $period)->value('id_calibration_group');

        if (!$groupId) {
            throw new DomainException("Calibration master for period $period is not set, please contact admin.");
        }

        return $groupId;
    }

    /**
     * Response submit form appraisal. Form di-submit via fetch (appraisal.js) dengan Accept JSON,
     * karena redirect akan di-follow fetch jadi 200 dan error tidak terlihat. Form biasa tetap redirect + flash.
     *
     * DomainException = pesan untuk user (422); exception lain = pesan generik (500), detail di log.
     */
    private function storeResponse(Request $request, string $redirectUrl, string $message, ?\Throwable $error = null)
    {
        if ($error) {
            $message = $error instanceof DomainException ? $error->getMessage() : $message;
        }

        if ($request->expectsJson()) {
            return response()->json(
                ['status' => $error ? 'error' : 'success', 'message' => $message],
                $error ? ($error instanceof DomainException ? 422 : 500) : 200
            );
        }

        return redirect($redirectUrl)->with($error ? 'error' : 'success', $message);
    }

    /**
     * List formData self appraisal karyawan pada periode tsb (untuk achievement tracking KPI).
     */
    private function employeeAppraisalForms(string $employeeId, $period): array
    {
        $formData = Appraisal::where('employee_id', $employeeId)->where('period', $period)->value('form_data');

        return json_decode($formData ?? '[]', true)['formData'] ?? [];
    }

    /** Schedule PA karyawan tidak sedang dibuka; hanya admin yang boleh lanjut lewat jalur on behalf. */
    private function reviewClosed(string $employeeId, ?string $type): bool
    {
        if ($type === 'onbehalf' && PaScheduleAccess::adminMayBypass($employeeId)) {
            return false;
        }

        return ! PaScheduleAccess::isOpen($employeeId);
    }

}
