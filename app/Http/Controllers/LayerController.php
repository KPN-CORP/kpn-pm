<?php

namespace App\Http\Controllers;

use App\Exports\InvalidApprovalAppraisalImport;
use App\Imports\ApprovalLayerAppraisalImport;
use Illuminate\Http\Request;
use App\Models\ApprovalLayer; 
use App\Models\ApprovalRequest;
use App\Models\Approval;
use App\Models\User;
use App\Models\Employee;
use Illuminate\Support\Facades\DB;
use RealRashid\SweetAlert\Facades\Alert;
use Maatwebsite\Excel\Facades\Excel;
use App\Imports\ApprovalLayerImport;
use App\Models\Appraisal;
use App\Models\AppraisalContributor;
use App\Models\ApprovalLayerAppraisal;
use App\Models\ApprovalLayerAppraisalBackup;
use App\Support\AppraisalLayerPeriod;
use Illuminate\Support\Facades\Log;
use App\Models\ApprovalLayerBackup;
use App\Models\Calibration;
use App\Models\EmployeeAppraisal;
use App\Models\Goal;
use App\Services\AppService;
use App\Services\ApprovalLayerImportService;
use Carbon\Carbon;
use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Yajra\DataTables\Facades\DataTables;

class LayerController extends Controller
{
    protected $category;
    protected $user;
    protected $appService;

    public function __construct(AppService $appService)
    {
        $this->appService = $appService;
        $this->user = Auth::user()->employee_id;
        $this->category = 'Goals';
    }

    function layer(Request $request) {
        // Baris tabel dimuat lewat layerData (server-side DataTables). Dulu
        // semua baris (±6.400) di-render ke HTML sehingga halaman ±13 MB.
        // Halaman pertama ikut dikirim di HTML supaya tabel langsung terisi.

        // The Employee model has no SoftDeletes trait, so deleted employees must be
        // excluded explicitly or they show up as selectable superiors.
        // Dipakai dropdown superior di modal Edit (layer.js).
        $employees = Employee::select('employee_id', 'fullname')
        // ->whereNotIn('job_level', ['2A', '2B', '2C', '2D', '3A', '3B','4A'])
        ->whereNull('deleted_at')
        ->orderBy('fullname', 'asc')
        ->get();

        return view('pages.layers.layer', [
            'parentLink' => 'Settings',
            'link' => 'Layers',
            'employees' => $employees,
            // Hanya business unit yang boleh dilihat user (restriction role).
            'groupCompanyOptions' => $this->layerQuery()
                ->select('emp.group_company')
                ->whereNotNull('emp.group_company')->where('emp.group_company', '!=', '')
                ->distinct()->orderBy('emp.group_company')->pluck('group_company'),
            'initialData' => $this->dataTableInitialPage($request, self::LAYER_COLUMNS, fn ($sub) => $this->layerData($sub), [[0, 'asc']]),
        ]);
    }

    /** Kolom tabel Layer (Goals), sama urutannya dengan layer.js. */
    private const LAYER_COLUMNS = [
        ['data' => 'DT_RowIndex', 'name' => 'DT_RowIndex', 'searchable' => 'false', 'orderable' => 'true'],
        ['data' => 'employee_id', 'name' => 'employee_id', 'searchable' => 'true', 'orderable' => 'true'],
        ['data' => 'fullname', 'name' => 'fullname', 'searchable' => 'true', 'orderable' => 'true'],
        ['data' => 'contribution_level_code', 'name' => 'contribution_level_code', 'searchable' => 'true', 'orderable' => 'true'],
        ['data' => 'office_area', 'name' => 'office_area', 'searchable' => 'true', 'orderable' => 'true'],
        ['data' => 'group_company', 'name' => 'group_company', 'searchable' => 'true', 'orderable' => 'true'],
        ['data' => 'superior', 'name' => 'superior', 'searchable' => 'true', 'orderable' => 'true'],
        ['data' => 'action', 'name' => 'action', 'searchable' => 'false', 'orderable' => 'false'],
    ];

    /**
     * Daftar layer (Goals) per karyawan sesuai restriction role user login.
     */
    private function layerQuery()
    {
        $roles = Auth::user()->roles;

        $restrictionData = [];
        if(!is_null($roles)){
            $restrictionData = json_decode($roles->first()->restriction, true);
        }

        $criteria = [
            'work_area_code' => $restrictionData['work_area_code'] ?? [],
            'group_company' => $restrictionData['group_company'] ?? [],
            'contribution_level_code' => $restrictionData['contribution_level_code'] ?? [],
        ];

        foreach ($criteria as $key => $value) {
            if (!is_array($value)) {
                $criteria[$key] = (array) $value;
            }
        }

        // Satu baris per karyawan yang punya layer. Agregasi superior
        // (GROUP_CONCAT) TIDAK dilakukan di sini: dulu seluruh ±18 rb baris
        // approval_layers di-group (±0,5 dtk) untuk setiap count & halaman.
        // Superior hanya dihitung untuk baris yang tampil (layerSuperiorsFor).
        // Left join dipertahankan: layer yang karyawannya tidak ada di
        // employees tetap muncul (nama kosong), sama seperti sebelumnya.
        return DB::query()
        ->fromSub(DB::table('approval_layers')->select('employee_id')->distinct(), 'al')
        ->select('al.employee_id', 'emp.fullname', 'emp.contribution_level_code', 'emp.group_company', 'emp.office_area')
        ->leftJoin('employees as emp', 'emp.employee_id', '=', 'al.employee_id')
        ->whereNull('emp.deleted_at') // Add condition to check if deleted_at is null
        ->when(!empty($criteria), function ($query) use ($criteria) {
            $query->where(function ($query) use ($criteria) {
            foreach ($criteria as $key => $values) {
                if (!empty($values)) {
                $query->whereIn("emp.$key", $values);
                }
            }
            });
        });
    }

    /**
     * Endpoint server-side DataTables untuk tabel Layer (Goals).
     * Pencarian bebas mencakup semua kolom yang tampil, termasuk nama
     * superior (L1..Ln), per kata seperti smart search client-side dulu.
     */
    public function layerData(Request $request)
    {
        // Urutan kolom Superior = teks nama superior per layer (dulu sort
        // client-side atas teks yang sama). Hanya dihitung saat diminta.
        $superiorSort = DB::raw("(SELECT GROUP_CONCAT(COALESCE(es.fullname, '') ORDER BY ls.layer ASC SEPARATOR '|')
            FROM approval_layers ls
            LEFT JOIN employees es ON es.employee_id = ls.approver_id AND es.deleted_at IS NULL
            WHERE ls.employee_id = al.employee_id)");

        $orderable = [
            0 => 'emp.fullname', // "#" dulu = urutan nama
            1 => 'al.employee_id',
            2 => 'emp.fullname',
            3 => 'emp.contribution_level_code',
            4 => 'emp.office_area',
            5 => 'emp.group_company',
            6 => $superiorSort,
        ];

        // Superior per karyawan hanya untuk baris yang tampil (maks. 25),
        // di-cache karena dipakai kolom Superior dan Actions.
        $superiors = [];
        $superiorOf = function ($row) use (&$superiors) {
            $id = (string) $row->employee_id;
            if (!array_key_exists($id, $superiors)) {
                $superiors[$id] = $this->layerSuperiorsFor([$id])[$id]
                    ?? (object) ['layers' => '', 'approver_ids' => '', 'approver_names' => ''];
            }
            return $superiors[$id];
        };

        return DataTables::query($this->layerQuery())
            ->addIndexColumn()
            ->filter(function ($q) use ($request) {
                if ($groupCompany = $this->layerViewGroupCompany($request)) {
                    $q->where('emp.group_company', $groupCompany);
                }

                $words = preg_split('/\s+/', trim((string) $request->input('search.value', '')), -1, PREG_SPLIT_NO_EMPTY);
                foreach ($words as $word) {
                    $like = '%' . addcslashes($word, '%_\\') . '%';
                    $q->where(function ($w) use ($like) {
                        foreach (['al.employee_id', 'emp.fullname', 'emp.contribution_level_code', 'emp.office_area', 'emp.group_company'] as $col) {
                            $w->orWhere($col, 'like', $like);
                        }
                        // nama superior aktif di salah satu layer
                        $w->orWhereExists(function ($s) use ($like) {
                            $s->selectRaw('1')
                                ->from('approval_layers as al2')
                                ->join('employees as e2', 'e2.employee_id', '=', 'al2.approver_id')
                                ->whereColumn('al2.employee_id', 'al.employee_id')
                                ->whereNull('e2.deleted_at')
                                ->where('e2.fullname', 'like', $like);
                        });
                    });
                }
            })
            ->order(function ($q) use ($request, $orderable) {
                $col = $orderable[(int) $request->input('order.0.column', 0)] ?? 'emp.fullname';
                $q->orderBy($col, $request->input('order.0.dir') === 'desc' ? 'desc' : 'asc')
                    ->orderBy('al.employee_id');
            })
            ->addColumn('superior', function ($row) use ($superiorOf) {
                $sup    = $superiorOf($row);
                $layers = explode('|', (string) $sup->layers);
                $names  = explode('|', (string) $sup->approver_names);
                $lines  = [];
                foreach ($layers as $i => $layer) {
                    $name = $names[$i] ?? '';
                    $lines[] = e('L' . $layer) . ' : ' . ($name !== '' ? e($name) : 'No approver available');
                }

                return implode('<br>', $lines);
            })
            ->addColumn('action', function ($row) use ($superiorOf) {
                $sup = $superiorOf($row);

                return '<button type="button" class="btn btn-sm btn-outline-warning open-edit-modal mb-1"'
                    . ' data-bs-employee-id="' . e($row->employee_id) . '"'
                    . ' data-bs-fullname="' . e($row->fullname) . '"'
                    . ' data-bs-app="' . e($sup->approver_ids) . '"'
                    . ' data-bs-layer="' . e($sup->layers) . '"'
                    . ' data-bs-app-name="' . e($sup->approver_names) . '"'
                    . ' title="Edit"><i class="ri-edit-box-line"></i></button>'
                    . ' <button type="button" class="btn btn-sm btn-outline-secondary open-view-modal mb-1" title="History"'
                    . ' onclick="viewHistory(\'' . e($row->employee_id) . '\')"><i class="ri-history-line"></i></button>';
            })
            ->only(['DT_RowIndex', 'employee_id', 'fullname', 'contribution_level_code', 'office_area', 'group_company', 'superior', 'action'])
            ->rawColumns(['superior', 'action'])
            ->toJson();
    }

    /**
     * Layer (Goals) per karyawan: nomor layer, id & nama superior, urut
     * per layer, dipisah '|'.
     *
     * @return array<string, object>  employee_id => {layers, approver_ids, approver_names}
     */
    private function layerSuperiorsFor(array $employeeIds): array
    {
        if (empty($employeeIds)) {
            return [];
        }

        return DB::table('approval_layers as al')
            ->select('al.employee_id')
            ->selectRaw("GROUP_CONCAT(al.layer ORDER BY al.layer ASC SEPARATOR '|') AS layers")
            ->selectRaw("GROUP_CONCAT(al.approver_id ORDER BY al.layer ASC SEPARATOR '|') AS approver_ids")
            // COALESCE keeps the position of every layer in the list: GROUP_CONCAT drops
            // NULLs, so an approver that no longer resolves to an active employee would
            // otherwise shift the remaining names onto the wrong layer.
            ->selectRaw("GROUP_CONCAT(COALESCE(emp1.fullname, '') ORDER BY al.layer ASC SEPARATOR '|') AS approver_names")
            // Only active approvers are resolved; a soft deleted one is rendered as
            // "No approver available" instead of showing an inactive employee.
            ->leftJoin('employees as emp1', function ($join) {
                $join->on('emp1.employee_id', '=', 'al.approver_id')
                    ->whereNull('emp1.deleted_at');
            })
            ->whereIn('al.employee_id', $employeeIds)
            ->groupBy('al.employee_id')
            ->get()
            ->keyBy(fn ($r) => (string) $r->employee_id)
            ->all();
    }

    /**
     * Respons DataTables untuk tampilan awal tabel, dibuat lewat endpoint
     * yang sama agar hasilnya identik dengan AJAX. yajra membaca
     * app('request'), jadi request diganti sementara. null = gagal (tabel
     * tetap bisa memuat lewat AJAX).
     */
    private function dataTableInitialPage(Request $request, array $columns, callable $endpoint, array $order = [], array $extra = []): ?array
    {
        $params = $extra + [
            'draw' => 1,
            'start' => 0,
            'length' => 25,
            'columns' => $columns,
            'search' => ['value' => '', 'regex' => 'false'],
        ];
        foreach ($order as $i => [$column, $dir]) {
            $params['order'][$i] = ['column' => $column, 'dir' => $dir];
        }

        $sub = Request::create($request->url(), 'GET', $params);
        $sub->setUserResolver($request->getUserResolver());

        $previous = app('request');
        app()->instance('request', $sub);
        app()->forgetInstance('datatables.request');

        try {
            $json = $endpoint($sub)->getData(true);
            // Info debug yajra (SQL, input) tidak perlu ikut ke HTML.
            unset($json['queries'], $json['input']);

            return $json;
        } catch (\Throwable $e) {
            Log::warning('DataTables initial page failed: ' . $e->getMessage());
            return null;
        } finally {
            app()->instance('request', $previous);
            app()->forgetInstance('datatables.request');
        }
    }

    function updatelayer(Request $req) {
        $employeeId = (string) $req->input('employee_id');
        // Select yang kosong dibuang dan layer diberi nomor ulang 1..n, supaya
        // tidak ada celah layer (dulu layer kosong di tengah tetap menambah nomor).
        $nikApps = array_values(array_filter(array_map('strval', (array) $req->input('nik_app', [])), fn ($id) => trim($id) !== ''));
        $jumlahNikApp = count($nikApps);
        $userId = Auth::id();

        // Jangan pernah menghapus layer tanpa pengganti yang valid.
        $layerError = null;
        if ($employeeId === '' || $jumlahNikApp === 0) {
            $layerError = 'Minimal Layer 1 harus diisi.';
        } elseif ($jumlahNikApp > ApprovalLayerImportService::MAX_LAYER) {
            $layerError = 'Maksimal '.ApprovalLayerImportService::MAX_LAYER.' layer.';
        } elseif (count(array_unique($nikApps)) !== $jumlahNikApp) {
            $layerError = 'Approver yang sama dipilih di lebih dari satu layer.';
        } elseif (in_array($employeeId, $nikApps, true)) {
            $layerError = 'Karyawan tidak boleh menjadi approver untuk dirinya sendiri.';
        } elseif (Employee::whereIn('employee_id', $nikApps)->whereNull('deleted_at')->distinct()->count('employee_id') !== $jumlahNikApp) {
            $layerError = 'Ada approver yang tidak ditemukan atau sudah tidak aktif.';
        }

        if ($layerError) {
            return redirect()->route('layer')->with('layer_import_errors', ["Layer {$employeeId} tidak diubah: {$layerError}"]);
        }

        DB::transaction(function () use ($employeeId, $nikApps, $jumlahNikApp, $userId) {

        $approvalLayersToDelete = ApprovalLayer::where('employee_id', $employeeId)->lockForUpdate()->get();

        foreach ($approvalLayersToDelete as $layer) {
            ApprovalLayerBackup::create([
                'employee_id' => $layer->employee_id,
                'approver_id' => $layer->approver_id,
                'layer' => $layer->layer,
                'updated_by' => $layer->updated_by,
                'created_at' => $layer->created_at,
                'updated_at' => $layer->updated_at,
            ]);
        }

        ApprovalLayer::where('employee_id', $employeeId)->delete();

        //$cek="";
        $layer=1;
        for ($jml=0; $jml < $jumlahNikApp; $jml++) {
            $approverId = $nikApps[$jml];

            if($approverId<>''){
                ApprovalLayer::create([
                    'employee_id' => $employeeId,
                    'approver_id' => $approverId,
                    'layer' => $layer,
                    'updated_by' => $userId
                ]);    

                if($layer===1){
                    $cekApprovalRequest = ApprovalRequest::where('category', $this->category)
                                         ->where('employee_id', $employeeId)
                                         ->where('status', ['pending', 'sendback'])
                                         ->get();

                    if ($cekApprovalRequest->isNotEmpty()) {
                        $approvalRequestIds = $cekApprovalRequest->pluck('id');
                
                        ApprovalRequest::where('category', $this->category)
                                       ->where('employee_id', $employeeId)
                                       ->where('status', ['pending', 'sendback'])
                                       ->update([
                                           'current_approval_id' => $approverId,
                                           'updated_by' => null,
                                           'updated_at' => null
                                       ]);

                        Approval::whereIn('request_id', $approvalRequestIds)
                                ->delete();
                    }
                }
            }
            $layer++;
        }

        });

        Log::info('Layer updated', ['employee_id' => $employeeId, 'approvers' => $nikApps]);

        Alert::success('Success');
        return redirect()->intended(route('layer', absolute: false));
    }

    public function importLayer(Request $request)
    {
        $request->validate([
            'excelFile' => 'required|mimes:xlsx,xls,csv'
        ]);
        
        // Seluruh file divalidasi dulu; layer baru diganti (dalam satu transaksi)
        // hanya kalau tidak ada satu error pun. Lihat ApprovalLayerImportService.
        $service = new ApprovalLayerImportService();
        $sheets = Excel::toArray([], $request->file('excelFile'));
        $parsed = $service->parse($sheets[0] ?? []);

        if ($parsed['errors']) {
            Log::warning('Layer import rejected', [
                'file' => $request->file('excelFile')->getClientOriginalName(),
                'errors' => array_slice($parsed['errors'], 0, 50),
                'error_count' => count($parsed['errors']),
            ]);

            return back()->with('layer_import_errors', $parsed['errors']);
        }

        $result = $service->apply($parsed['layers'], Auth::id());

        Log::info('Layer import applied', $result + [
            'file' => $request->file('excelFile')->getClientOriginalName(),
            'fixed_ids' => $parsed['fixed_ids'],
        ]);

        $message = "Layer {$result['employees']} karyawan berhasil diimport ({$result['inserted']} baris).";
        if ($parsed['fixed_ids']) {
            $message .= " {$parsed['fixed_ids']} ID tanpa angka 0 di depan sudah dikoreksi otomatis.";
        }

        return back()->with('layer_import_success', $message);
    }

    public function show(Request $request)
    {
        $employeeId = $request->input('employee_id');
        
        $approvalLayers1 = DB::table('approval_layer_backups as al')
        ->select('al.employee_id', 'emp.fullname', 'emp.job_level', 'emp.contribution_level_code', 'emp.group_company', 'emp.office_area', 'al.updated_by', 'al.updated_at', 'usr.name')
        ->selectRaw("GROUP_CONCAT(al.layer ORDER BY al.layer ASC SEPARATOR '|') AS layers")
        ->selectRaw("GROUP_CONCAT(al.approver_id ORDER BY al.layer ASC SEPARATOR '|') AS approver_ids")
        ->selectRaw("GROUP_CONCAT(emp1.fullname ORDER BY al.layer ASC SEPARATOR '|') AS approver_names")
        ->selectRaw("GROUP_CONCAT(emp1.job_level ORDER BY al.layer ASC SEPARATOR '|') AS approver_job_levels")
        ->leftJoin('employees as emp', 'emp.employee_id', '=', 'al.employee_id')
        ->leftJoin('employees as emp1', 'emp1.employee_id', '=', 'al.approver_id')
        ->leftJoin('users as usr', 'usr.id', '=', 'al.updated_by')
        ->groupBy('al.employee_id', 'emp.fullname', 'emp.job_level', 'emp.contribution_level_code', 'emp.group_company', 'emp.office_area', 'al.updated_by', 'al.updated_at', 'usr.name')
        ->orderBy('al.updated_at', 'desc')
        ->where('al.employee_id', $employeeId)
        ->get();

        $approvalLayers2 = DB::table('approval_layers as al')
        ->select('al.employee_id', 'emp.fullname', 'emp.job_level', 'emp.contribution_level_code', 'emp.group_company', 'emp.office_area', 'al.updated_by', 'al.updated_at', 'usr.name')
        ->selectRaw("GROUP_CONCAT(al.layer ORDER BY al.layer ASC SEPARATOR '|') AS layers")
        ->selectRaw("GROUP_CONCAT(al.approver_id ORDER BY al.layer ASC SEPARATOR '|') AS approver_ids")
        ->selectRaw("GROUP_CONCAT(emp1.fullname ORDER BY al.layer ASC SEPARATOR '|') AS approver_names")
        ->selectRaw("GROUP_CONCAT(emp1.job_level ORDER BY al.layer ASC SEPARATOR '|') AS approver_job_levels")
        ->leftJoin('employees as emp', 'emp.employee_id', '=', 'al.employee_id')
        ->leftJoin('employees as emp1', 'emp1.employee_id', '=', 'al.approver_id')
        ->leftJoin('users as usr', 'usr.id', '=', 'al.updated_by')
        ->groupBy('al.employee_id', 'emp.fullname', 'emp.job_level', 'emp.contribution_level_code', 'emp.group_company', 'emp.office_area', 'al.updated_by', 'al.updated_at', 'usr.name')
        ->orderBy('al.updated_at', 'desc')
        ->where('al.employee_id', $employeeId)
        ->get();

        $approvalLayers = $approvalLayers2->merge($approvalLayers1);

        return response()->json($approvalLayers);
    }

    function layerAppraisal(Request $request) {
        // Baris tabel dimuat lewat layerAppraisalData (server-side DataTables).
        // Dulu seluruh employees_pa (±6.400 baris) di-render ke HTML plus
        // di-dump lagi sebagai JSON, sehingga halaman ±8 MB.
        //
        // Halaman pertama (25 baris, tanpa search/urutan) ikut dikirim di HTML
        // supaya tabel langsung terisi tanpa menunggu request AJAX kedua.
        // Layer Setting mengelola (edit/import/duplicate) layer periode
        // appraisal berjalan; periode lain hanya bisa dilihat (?period=).
        $layerPeriod = AppraisalLayerPeriod::active();
        $available = AppraisalLayerPeriod::available();
        $viewPeriod = $this->layerViewPeriod($request);
        $viewGroupCompany = $this->layerViewGroupCompany($request);

        $periodOptions = collect($available)->push($layerPeriod)->unique()->sortDesc()->values()->all();

        return view('pages.layers.layer-appraisal', [
            'parentLink' => 'Settings',
            'link' => 'Layers',
            'initialData' => $this->dataTableInitialPage($request, self::LAYER_APPRAISAL_COLUMNS, fn ($sub) => $this->layerAppraisalData($sub), [], ['period' => $viewPeriod, 'group_company' => $viewGroupCompany]),
            'layerPeriod' => $layerPeriod,
            'viewPeriod' => $viewPeriod,
            'isActivePeriod' => $viewPeriod === $layerPeriod,
            'periodOptions' => $periodOptions,
            'viewGroupCompany' => $viewGroupCompany,
            // Hanya business unit yang boleh dilihat user (restriction role).
            'groupCompanyOptions' => $this->layerAppraisalQuery()
                ->whereNotNull('group_company')->where('group_company', '!=', '')
                ->distinct()->orderBy('group_company')->pluck('group_company'),
            // Peringatan "belum ada layer" mengacu ke layer manager; baris
            // peers/subordinate hasil Propose 360 saja belum cukup.
            'layerPeriodFilled' => ApprovalLayerAppraisal::where('layer_type', 'manager')->exists(),
            'sourcePeriods' => array_values(array_filter($available, fn ($p) => $p < $layerPeriod)),
        ]);
    }

    /**
     * Periode layer yang dilihat dari ?period=. Hanya periode yang punya
     * layer atau periode berjalan; selain itu kembali ke periode berjalan.
     */
    private function layerViewPeriod(Request $request): ?int
    {
        $active = AppraisalLayerPeriod::active();
        $requested = (int) $request->input('period');

        return $requested && in_array($requested, AppraisalLayerPeriod::available(), true) ? $requested : $active;
    }

    /**
     * Filter business unit dari ?group_company=. null = semua.
     */
    private function layerViewGroupCompany(Request $request): ?string
    {
        $value = $request->input('group_company');

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Salin layer dari periode sebelumnya ke periode appraisal berjalan,
     * hanya untuk karyawan yang dicentang di tabel. Jenis layer yang sudah
     * ada di periode berjalan dilewati.
     */
    public function layerAppraisalDuplicate(Request $request)
    {
        $to = AppraisalLayerPeriod::active();

        $validated = $request->validate([
            'from_period' => ['required', 'integer', 'lt:'.$to],
            'layer_types' => ['required', 'array', 'min:1'],
            'layer_types.*' => ['in:manager,peers,subordinate,calibrator'],
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => ['string'],
        ], [
            'layer_types.required' => 'Select at least one layer type to duplicate.',
            'employee_ids.required' => 'Select at least one employee to duplicate.',
        ]);

        // Hanya karyawan yang boleh dikelola user ini (restriction role).
        $employeeIds = $this->layerAppraisalQuery()
            ->whereIn('employee_id', array_values(array_unique(array_map('strval', $validated['employee_ids']))))
            ->pluck('employee_id')
            ->all();

        if (empty($employeeIds)) {
            return redirect()->route('layer-appraisal')->with('error', 'None of the selected employees can be duplicated.');
        }

        $from = (int) $validated['from_period'];
        $result = ApprovalLayerAppraisal::duplicatePeriod($from, $to, $validated['layer_types'], Auth::id(), $employeeIds);

        Log::channel('audit')->info('layer_appraisal.duplicate_period', [
            'from_period' => $from,
            'to_period' => $to,
            'layer_types' => $validated['layer_types'],
            'selected_employee_ids' => $employeeIds,
            'employees' => $result['employees'],
            'rows' => $result['rows'],
            'actor_user_id' => Auth::id(),
            'actor_employee_id' => Auth::user()?->employee_id,
        ]);

        return redirect()->route('layer-appraisal')->with('success',
            "Duplicated {$result['rows']} layer rows for {$result['employees']} of " . count($employeeIds) . " selected employees from period {$from} to {$to}."
            . ($result['employees'] < count($employeeIds) ? ' Employees without layers in that period, or whose selected layer types were already set, were skipped.' : ''));
    }

    /** Kolom tabel Layer Appraisal, sama urutannya dengan layer-appraisal.js. */
    private const LAYER_APPRAISAL_COLUMNS = [
        ['data' => 'select', 'name' => 'select', 'searchable' => 'false', 'orderable' => 'false'],
        ['data' => 'DT_RowIndex', 'name' => 'DT_RowIndex', 'searchable' => 'false', 'orderable' => 'false'],
        ['data' => 'employee', 'name' => 'fullname', 'searchable' => 'true', 'orderable' => 'true'],
        ['data' => 'company_name', 'name' => 'company_name', 'searchable' => 'true', 'orderable' => 'true'],
        ['data' => 'office_area', 'name' => 'office_area', 'searchable' => 'true', 'orderable' => 'true'],
        ['data' => 'group_company', 'name' => 'group_company', 'searchable' => 'true', 'orderable' => 'true'],
        ['data' => 'action', 'name' => 'action', 'searchable' => 'false', 'orderable' => 'false'],
    ];

    /**
     * Daftar karyawan Layer Appraisal sesuai restriction role user login
     * (group_company / contribution_level_code / work_area_code).
     */
    private function layerAppraisalQuery()
    {
        $roles = Auth::user()->roles;

        $restrictionData = [];
        if(!is_null($roles)){
            $restrictionData = json_decode($roles->first()->restriction, true);
        }

        $criteria = [
            'work_area_code' => $restrictionData['work_area_code'] ?? [],
            'group_company' => $restrictionData['group_company'] ?? [],
            'contribution_level_code' => $restrictionData['contribution_level_code'] ?? [],
        ];

        $query = EmployeeAppraisal::query();

        $query->where(function ($query) use ($criteria) {
            foreach ($criteria as $key => $value) {
                if ($value !== null && !empty($value)) {
                    $query->whereIn($key, $value);
                }
            }
        });

        return $query->whereNull('deleted_at');
    }

    /**
     * Endpoint server-side DataTables untuk tabel Layer Appraisal.
     * Pencarian bebas mencakup semua kolom yang tampil (nama, employee id,
     * company, office location, business unit), per kata seperti smart
     * search DataTables client-side sebelumnya.
     */
    public function layerAppraisalData(Request $request)
    {
        $period = $this->appService->appraisalPeriod();

        $searchable = ['fullname', 'employee_id', 'company_name', 'office_area', 'group_company'];
        // Indeks kolom tabel (kolom 0 = checkbox, 1 = nomor).
        $orderable  = [2 => 'fullname', 3 => 'company_name', 4 => 'office_area', 5 => 'group_company'];
        $layerPeriod = $this->layerViewPeriod($request);
        $isActivePeriod = $layerPeriod === AppraisalLayerPeriod::active();

        // Seluruh query (termasuk withCount layer) membaca periode yang dilihat.
        return AppraisalLayerPeriod::using($layerPeriod, fn () => $this->layerAppraisalDataTable($request, $period, $searchable, $orderable, $layerPeriod, $isActivePeriod));
    }

    private function layerAppraisalDataTable(Request $request, $period, array $searchable, array $orderable, ?int $layerPeriod, bool $isActivePeriod)
    {

        $query = $this->layerAppraisalQuery()
            ->select('id', 'fullname', 'employee_id', 'group_company', 'company_name', 'office_area')
            ->withCount(['calibration as approved_calibration_count' => function ($q) use ($period) {
                $q->where('status', 'Approved')->where('period', $period);
            }])
            // layer periode berjalan (relasi kena global scope periode)
            ->withCount(['appraisalLayer as current_layer_count']);

        return DataTables::eloquent($query)
            ->addIndexColumn()
            ->filter(function ($q) use ($request, $searchable) {
                if ($groupCompany = $this->layerViewGroupCompany($request)) {
                    $q->where('group_company', $groupCompany);
                }

                $words = preg_split('/\s+/', trim((string) $request->input('search.value', '')), -1, PREG_SPLIT_NO_EMPTY);
                foreach ($words as $word) {
                    $like = '%' . addcslashes($word, '%_\\') . '%';
                    $q->where(function ($w) use ($searchable, $like) {
                        foreach ($searchable as $col) {
                            $w->orWhere($col, 'like', $like);
                        }
                    });
                }
            })
            ->order(function ($q) use ($request, $orderable) {
                $col = $orderable[(int) $request->input('order.0.column', -1)] ?? null;
                if ($col) {
                    $q->orderBy($col, $request->input('order.0.dir') === 'desc' ? 'desc' : 'asc');
                }
                $q->orderBy('id');
            })
            // Checkbox duplicate hanya untuk periode berjalan.
            ->addColumn('select', fn ($row) => $isActivePeriod
                ? '<input type="checkbox" class="form-check-input layer-select" value="' . e($row->employee_id) . '" aria-label="Select ' . e($row->fullname) . '">'
                : '')
            ->addColumn('employee', fn ($row) => e($row->fullname) . ' <span class="text-muted">' . e($row->employee_id) . '</span>'
                . ($row->current_layer_count ? '' : ' <span class="badge bg-warning-subtle text-warning ms-1" title="No appraisal layer has been set for period ' . e($layerPeriod) . '">Layer not set</span>'))
            ->addColumn('action', function ($row) use ($isActivePeriod, $layerPeriod) {
                $view = '<button type="button" class="btn btn-sm rounded btn-outline-info me-1" data-bs-toggle="modal" data-bs-target="#detailModal" data-bs-id="' . e($row->employee_id) . '" data-period="' . e($layerPeriod) . '"><i class="ri-eye-line fs-16"></i></button>';

                // Periode lalu hanya bisa dilihat, tidak diedit.
                if (! $isActivePeriod) {
                    return $view;
                }

                $edit = $row->approved_calibration_count
                    ? '<button type="button" onclick="alert(\'Cannot changes layer, This employee already on calibration proccess.\')" class="btn btn-sm rounded btn-light me-1"><i class="ri-edit-box-line fs-16"></i></button>'
                    : '<a href="' . e(route('layer-appraisal.edit', $row->employee_id)) . '" class="btn btn-sm rounded btn-outline-warning me-1"><i class="ri-edit-box-line fs-16"></i></a>';

                return $edit . $view;
            })
            ->only(['select', 'DT_RowIndex', 'employee', 'company_name', 'office_area', 'group_company', 'action'])
            ->rawColumns(['select', 'employee', 'action'])
            ->toJson();
    }

    function layerAppraisalEdit(Request $request) {

        $roles = Auth::user()->roles;

        $restrictionData = [];
        if(!is_null($roles)){
            $restrictionData = json_decode($roles->first()->restriction, true);
        }
        
        $permissionGroupCompanies = $restrictionData['group_company'] ?? [];
        $permissionCompanies = $restrictionData['contribution_level_code'] ?? [];
        $permissionLocations = $restrictionData['work_area_code'] ?? [];

        $criteria = [
            'work_area_code' => $permissionLocations,
            'group_company' => $permissionGroupCompanies,
            'contribution_level_code' => $permissionCompanies,
        ];

        $parentLink = 'Settings';
        $link = 'Layers';

        foreach ($criteria as $key => $value) {
            if (!is_array($value)) {
                $criteria[$key] = (array) $value;
            }
        }

        $datas = EmployeeAppraisal::select('fullname', 'employee_id', 'date_of_joining', 'group_company', 'company_name', 'unit', 'designation', 'office_area', 'manager_l1_id')->with(['appraisalLayer' => function($query) {
            $query->with(['approver' => function($subquery) {
                $subquery->select('fullname', 'employee_id', 'designation');
            }])->select('employee_id', 'approver_id', 'layer_type', 'layer');
        }])
        ->where('employee_id', $request->id)
        ->first();

        if ($datas) {
            $datas->formattedDoj = $this->appService->formatDate($datas->date_of_joining);
        }

        $groupLayers = $datas->appraisalLayer->groupBy('layer_type')->map(function ($layers) {
            return $layers->sortBy('layer')->values();
        });

        $calibratorCount = isset($groupLayers['calibrator']) ? $groupLayers['calibrator']->count() : 1;

        // Approver tersimpan per jenis & nomor layer (peers[2] = Peers 2),
        // supaya tiap dropdown menampilkan layer yang benar walau ada yang
        // kosong di tengah. Manager hanya satu.
        // Belum ada layer manager di periode berjalan: usulkan atasan dari
        // data HR (employees.manager_l1_id), sama dengan Propose 360.
        $layerManager = optional($groupLayers['manager'] ?? collect())->first()?->approver_id;
        $managerFromEmployee = ! $layerManager && $datas->manager_l1_id;
        $selectedLayers = [
            'manager' => [1 => $layerManager ?: ($datas->manager_l1_id ?: null)],
        ];
        foreach (['peers', 'subordinate'] as $type) {
            foreach ($groupLayers[$type] ?? [] as $layer) {
                $selectedLayers[$type][(int) $layer->layer] = $layer->approver_id;
            }
        }

        // Dropdown memakai Select2 AJAX ke /search-employee (tabel employees),
        // jadi cukup opsi yang sedang terpilih. Dulu tiap dropdown berisi
        // semua employees_pa, sehingga approver yang dipilih lewat pencarian
        // tapi tidak ada di employees_pa (mis. karyawan baru) tampil kosong
        // saat halaman dibuka lagi, dan hilang bila disimpan ulang.
        $approverIds = $datas->appraisalLayer->pluck('approver_id')->push($selectedLayers['manager'][1])->filter()->map('strval')->unique()->values();
        $approverNames = Employee::whereIn('employee_id', $approverIds)->pluck('fullname', 'employee_id')->all()
            + EmployeeAppraisal::withTrashed()->whereIn('employee_id', $approverIds)->pluck('fullname', 'employee_id')->all();

        return view('pages.layers.layer-appraisal-edit', [
            'parentLink' => $parentLink,
            'link' => $link,
            'datas' => $datas,
            'calibratorCount' => $calibratorCount,
            'groupLayers' => $groupLayers,
            'selectedLayers' => $selectedLayers,
            'approverNames' => $approverNames,
            'managerFromEmployee' => $managerFromEmployee,
        ]);
    }

    public function layerAppraisalUpdate(Request $request)
    {
        $userId = Auth::id();
        $period = $this->appService->appraisalPeriod();

        // Define validation rules
        $validator = Validator::make($request->all(), [
            'employee_id' => 'required|string',
            'manager' => 'nullable|string|exists:employees,employee_id',
            'peers' => 'nullable|array',
            'peers.*' => 'nullable|string|exists:employees,employee_id', // Validate each peer ID
            'subs' => 'nullable|array',
            'subs.*' => 'nullable|string|exists:employees,employee_id', // Validate each subordinate ID
            'calibrators' => 'nullable|array',
            'calibrators.*' => 'nullable|string|exists:employees,employee_id', // Validate each calibrator ID
        ]);

        // Check if the validation fails
        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput(); // Return validation errors
        }

        // Retrieve validated data
        $validated = $validator->validated();

        // Manager data
        $manager = $validated['manager'] ?? null;
        $peers = $validated['peers'] ?? [];
        $subs = $validated['subs'] ?? [];
        $calibrators = $validated['calibrators'] ?? [];

        $currentLayers = ApprovalLayerAppraisal::with(['approver'])->where('employee_id', $validated['employee_id'])
                                       ->whereIn('layer_type', ['manager', 'peers', 'subordinate'])
                                       ->get();
        $currentPeers = $currentLayers->where('layer_type', 'peers');

        // Get the manager (assuming there is only one)
        $currentManager = $currentLayers->where('layer_type', 'manager')->first();

        // Get all peers (already limited by the database to a max of 3)
        // approver_id, bukan approver.employee_id: relasi approver hanya mencari di
        // employees_pa, sehingga approver di luar employees_pa terbaca null dan
        // contributor-nya tidak pernah dibersihkan saat dihapus dari layer.
        $currentPeers = $currentLayers->where('layer_type', 'peers')->pluck('approver_id')->toArray();

        $peersToDelete = array_diff($currentPeers, $peers);
        
        // Get all subordinates (already limited by the database to a max of 3)
        $currentSub = $currentLayers->where('layer_type', 'subordinate')->pluck('approver_id')->toArray();
        $subsToDelete = array_diff($currentSub, $subs);

        // return response()->json($peersToDelete);

        
        $approvalRequest = ApprovalRequest::where('employee_id', $validated['employee_id'])->where('category', 'Appraisal')->where('period', $period)->first();

        // $firstNonNullValue = reset(array_filter($calibrators));

        $filteredCalibrator = array_filter($calibrators, fn($value) => !is_null($value) && $value !== '');

        // Now reset the filtered array to get the first non-null, non-empty value
        $firstNonNullCalibrator = reset($filteredCalibrator);

        // employees_pa.id manager saat ini (dipakai sebagai created_by). null bila
        // tidak ada manager atau manager tidak ada di employees_pa: semua cek
        // "dibuat oleh manager" di bawah lalu dilewati. Jangan dibandingkan
        // dengan null: where('created_by', null) = IS NULL dan bisa salah hapus.
        $currentManagerPaId = $currentManager?->approver?->id;

        if ($approvalRequest && $currentManagerPaId) {
            $checkCalibration = Calibration::where('appraisal_id', $approvalRequest->form_id)->where('created_by', $currentManagerPaId)->where('status', 'Pending')->first();

            // Check if a record was found, then update `approver_id` and `updated_by` fields
            if ($checkCalibration && $checkCalibration->approver_id != $firstNonNullCalibrator) {
                $checkCalibration->approver_id = $firstNonNullCalibrator; // Assign the new approver ID
                $checkCalibration->updated_by = Auth::id(); // Set the current authenticated user as `updated_by`
                $checkCalibration->save(); // Save changes to the database
            }
        }
        
        if ($currentManager) {
            if($currentManager->approver_id != $manager){
                // Check if the employee record exists
                if ($approvalRequest) {

                    $appraisal = $currentManagerPaId
                        ? Appraisal::where('id', $approvalRequest->form_id)->where('created_by', $currentManagerPaId)->first()
                        : null;
        
                    if ($currentManagerPaId && $approvalRequest->created_by == $currentManagerPaId) {
                        // Soft delete the record
                        $approvalRequest->delete();

                        if ($appraisal) {
                            // Soft delete the record
                            $appraisal->delete();
                            
                        }
                        
                    } else {
                        // Update the current_approval_id if not created by the current user
                        $approvalRequest->update([
                            'current_approval_id' => $manager,
                            'status' => 'Pending'
                        ]);
                        
                    }
        
                    $calibration = $currentManagerPaId
                        ? Calibration::where('appraisal_id', $approvalRequest->form_id)->where('created_by', $currentManagerPaId)->where('status', 'Pending')->first()
                        : null;
        
                    if ($calibration) {
                        // Soft delete the record
                        $calibration->delete();
                        
                    }
        
                    $contributor = AppraisalContributor::where('appraisal_id', $approvalRequest->form_id)->where('contributor_id', $currentManager->approver_id)->first();
        
                    if ($contributor) {
                        // Soft delete the record
                        $contributor->delete();
                        
                    }
        
                }
            }
        }

        if ($currentManager && $approvalRequest) {
            if($currentManagerPaId && $approvalRequest->created_by == $currentManagerPaId){

            AppraisalContributor::where('appraisal_id', $approvalRequest->form_id)
                                ->whereIn('contributor_type', ['peers', 'subordinate'])
                                ->delete();

            }else{
                if (!empty($peersToDelete)) {
                    foreach ($peersToDelete as $peerId) {
                        // Find the record in the AppraisalContributor table based on appraisal_id and contributor_id
                        $contributor = AppraisalContributor::where('appraisal_id', $approvalRequest->form_id)
                            ->where('contributor_id', $peerId)
                            ->where('contributor_type', 'peers')
                            ->first();
                
                        // If a record is found, perform a soft delete
                        if ($contributor) {
                            $contributor->delete();
                        }
                    }
                }
        
                if (!empty($subsToDelete)) {
                    // Iterate through each peer that needs to be deleted
                    foreach ($subsToDelete as $subId) {
                        // Find the record in the AppraisalContributor table based on appraisal_id and contributor_id
                        $contributor = AppraisalContributor::where('appraisal_id', $approvalRequest->form_id)
                            ->where('contributor_id', $subId)
                            ->where('contributor_type', 'subordinate')
                            ->first();
                
                        // If a record is found, perform a soft delete
                        if ($contributor) {
                            $contributor->delete();
                        }
                    }
                }
            }
        }

        
        // Backup + audit sebelum menghapus: save manual menghapus SEMUA layer
        // karyawan lalu menulis ulang dari form. Tanpa jejak ini, peers/
        // subordinate hasil Proposed 360 yang ikut terhapus (form lama / field
        // kosong) tidak bisa dilacak siapa dan kapan.
        $existingLayers = ApprovalLayerAppraisal::where('employee_id', $validated['employee_id'])->get();

        foreach ($existingLayers as $layer) {
            ApprovalLayerAppraisalBackup::create([
                'employee_id' => $layer->employee_id,
                'approver_id' => $layer->approver_id,
                'layer_type'  => $layer->layer_type,
                'layer'       => $layer->layer,
                'period'      => $layer->period,
                'created_by'  => $userId ?? 0,
            ]);
        }

        $layerSummary = fn ($rows) => collect($rows)
            ->groupBy('layer_type')
            ->map(fn ($g) => $g->sortBy('layer')->pluck('approver_id')->values()->all())
            ->all();

        Log::channel('audit')->info('layer_appraisal.manual_update', [
            'employee_id' => $validated['employee_id'],
            'actor_user_id' => $userId,
            'actor_employee_id' => Auth::user()?->employee_id,
            'before' => $layerSummary($existingLayers),
            'after' => [
                'manager' => array_values(array_filter([$manager])),
                'peers' => array_values(array_filter($peers)),
                'subordinate' => array_values(array_filter($subs)),
                'calibrator' => array_values(array_filter($calibrators)),
            ],
        ]);

        // Delete existing records for the employee_id
        ApprovalLayerAppraisal::where('employee_id', $validated['employee_id'])->delete();

        // Update manager
        if (!is_null($manager)) {
            ApprovalLayerAppraisal::create(
                [
                    'layer_type' => 'manager',
                    'employee_id' => $validated['employee_id'],
                    'approver_id' => $manager,
                    'created_by' => $userId
                ]
            );
        }

        // Update peers, ignoring null entries
        if (is_array($peers)) {
            foreach ($peers as $index => $peer) {
                if (!is_null($peer)) {
                    ApprovalLayerAppraisal::create(
                        [
                            'layer_type' => 'peers',
                            'layer' => $index + 1,
                            'employee_id' => $validated['employee_id'],
                            'approver_id' => $peer,
                            'created_by' => $userId
                        ]
                    );
                }
            }
        }

        // Update subs, ignoring null entries
        if (is_array($subs)) {
            foreach ($subs as $index => $sub) {
                if (!is_null($sub)) {
                    ApprovalLayerAppraisal::create(
                        [
                            'layer_type' => 'subordinate',
                            'layer' => $index + 1,
                            'employee_id' => $validated['employee_id'],
                            'approver_id' => $sub,
                            'created_by' => $userId
                        ]
                    );
                }
            }
        }

        // Update calibrators, ignoring null entries
        if (is_array($calibrators)) {
            foreach ($calibrators as $index => $calibrator) {
                if (!is_null($calibrator)) {
                    ApprovalLayerAppraisal::create(
                        [
                            'layer_type' => 'calibrator',
                            'layer' => $index + 1,
                            'employee_id' => $validated['employee_id'],
                            'approver_id' => $calibrator,
                            'created_by' => $userId
                        ]
                    );
                }
            }
        }

        // Redirect back to layer-appraisal page
        return redirect()->route('layer-appraisal')->with('success', 'Appraisal layers updated successfully.');
    }

    public function layerAppraisalImport(Request $request)
    {
        $period = $this->appService->appraisalPeriod();

        try {
            $request->validate([
                'excelFile' => 'required|mimes:xlsx,xls,csv'
            ]);
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        try {
            // Get the ID of the currently authenticated user
            $userId = Auth::id();
    
            // Initialize the import process with the user ID and period
            $import = new ApprovalLayerAppraisalImport($userId, $period, ApprovalLayerAppraisalImport::canImportKpiUnit());
    
            // Perform the import
            Excel::import($import, $request->file('excelFile'));
    
            // Check for any invalid employees
            $invalidEmployees = $import->getInvalidEmployees();
            $message = 'Data imported successfully.';
    
            if (!empty($invalidEmployees)) {
                session()->put('invalid_employees', $invalidEmployees);
                $message .= ' With some errors. <a href="' . route('export.invalid.layer.appraisal') . '">Click here to download the list of errors.</a>';
            }
    
            return redirect()->back()->with('success', $message);
    
        } catch (ValidationException $e) {
            // Catch the validation exception and redirect back with a custom error message
            return redirect()->back()->with('error', $e->errors()['error'][0]);
        } catch (\Exception $e) {
            // Handle any other exceptions
            return redirect()->back()->with('error', 'An unexpected error occurred during the import process. Please try again.');
        }

    }

    /**
     * Download template import Layer Appraisal. Kolom KPI Unit hanya untuk
     * user yang boleh import KPI Unit (config/kpi_unit.php).
     */
    public function layerAppraisalTemplate()
    {
        $withKpiUnit = ApprovalLayerAppraisalImport::canImportKpiUnit();

        // Isi employee_id + nama karyawan yang boleh dikelola admin ini
        $employees = $this->layerAppraisalQuery()
            ->orderBy('fullname')
            ->get(['employee_id', 'fullname'])
            ->map(fn ($e) => [$e->employee_id, trim((string) $e->fullname)]);

        return Excel::download(new \App\Exports\LayerAppraisalImportTemplate($withKpiUnit, $employees, AppraisalLayerPeriod::active()), 'template_import_appraisal_layer.xlsx');
    }

    public function exportInvalidLayerAppraisal()
    {
        // Retrieve the invalid employees from the session or another source
        $invalidEmployees = session('invalid_employees');

        if (empty($invalidEmployees)) {
            return redirect()->back()->with('success', 'No invalid employees to export.');
        }

        // Export the invalid employees to an Excel file
        return Excel::download(new InvalidApprovalAppraisalImport($invalidEmployees), 'errors_layer_import.xlsx');
    }

    public function getEmployeeLayerDetails($employeeId)
    {
        try {
            // Validate employee ID format (assuming numeric for this example)
            if (!is_numeric($employeeId)) {
                return response()->json(['error' => 'Invalid employee ID format'], 400);
            }

            // Cache the employee data to reduce database queries
            $employee = Cache::remember("employee_{$employeeId}", 60, function () use ($employeeId) {
                return EmployeeAppraisal::where('employee_id', $employeeId)->firstOrFail();
            });

            $doj = Carbon::parse($employee->date_of_joining);

            // Layer periode yang sedang dilihat di tabel (?period=).
            $history = AppraisalLayerPeriod::using($this->layerViewPeriod(request()), fn () => ApprovalLayerAppraisal::with(['approver', 'createBy', 'updateBy'])
                ->where('employee_id', $employeeId)
                ->orderByRaw("FIELD(layer_type, 'manager', 'peers', 'subordinate', 'calibrator')")
                ->orderByRaw('CAST(layer AS UNSIGNED)')
                ->get());

            // Relasi approver hanya mencari di employees_pa; approver yang
            // hanya ada di employees (mis. karyawan baru) diambil namanya dari
            // employees supaya modal tidak gagal.
            $missingApproverIds = $history->filter(fn ($entry) => ! $entry->approver)->pluck('approver_id')->unique()->values();
            $fallbackNames = $missingApproverIds->isEmpty()
                ? collect()
                : Employee::whereIn('employee_id', $missingApproverIds)->pluck('fullname', 'employee_id');

            // Build the response data structure
            $data = [
                'fullname' => $employee->fullname,
                'employee_id' => $employee->employee_id,
                'formattedDoj' => $doj->format('d M Y'),
                'group_company' => $employee->group_company,
                'company_name' => $employee->company_name,
                'unit' => $employee->unit,
                'designation' => $employee->designation_name,
                'office_area' => $employee->office_area,
                'history' => $history->map(function($entry) use ($fallbackNames) {
                    return [
                        'layer_type' => $entry->layer_type,
                        'layer' => $entry->layer,
                        'fullname' => $entry->approver?->fullname ?? $fallbackNames[$entry->approver_id] ?? $entry->approver_id,
                        'employee_id' => $entry->approver?->employee_id ?? $entry->approver_id,
                        // Perubahan terakhir: update bila pernah diubah, selain itu
                        // saat dibuat (baris baru hanya mengisi created_*).
                        'updated_by' => ($entry->updated_at && $entry->updateBy)
                            ? $entry->updateBy->fullname.' ('. $entry->updateBy->employee_id .')'
                            : ($entry->createBy ? $entry->createBy->fullname.' ('. $entry->createBy->employee_id .')' : 'System'),
                        'updated_at' => ($entry->updated_at ?? $entry->created_at)?->format('Y-m-d H:i:s'),
                    ];
                }),
            ];

            return response()->json($data);
        } catch (ModelNotFoundException $e) {
            return response()->json(['error' => 'Employee not found'], 404);
        } catch (Exception $e) {
            return response()->json(['error' => 'An unexpected error occurred'], 500);
        }
    }

}