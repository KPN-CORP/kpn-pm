<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Employee;
use App\Models\EmployeeAppraisal;
use App\Models\EmployeePaProfile;
use App\Models\User;
use App\Models\ApprovalLayer;
use App\Models\Location;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use App\Support\PaScheduleAccess;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Console\Command;
use App\Jobs\ProcessEmployeeData;

class EmployeeController extends Controller
{
    function employee() {
        $link = 'employee';

        $employees = employee::all();
        $locations = Location::orderBy('area')->get();

        return view('pages.employees.employee', [
            'link' => $link,
            'employees' => $employees,
            'locations' => $locations,
        ]);        
    }
    public function EmployeeInactive()
    {
        Log::info('EmployeeInactive method started.'); // Logging start

        // URL API
        $url = 'https://kpncorporation.darwinbox.com/masterapi/employee';

        // Data untuk request
        $data = [
            "api_key" => "08250fed4ef60d6c22fe007afd929c0f98ba0da2a73554921f8569a93ec25970e032fd4616f9d934251cba0489f868448c35017d84f7f6e80096610590d0e406",
            "datasetKey" => "11825c66855343b39a819a78eefc7bfb93d9ede4ca6f632e6f24a22295e24169f04eb795018eba86b448f35c886f866329b9acaac1b5e814814ca471a2a9460c"
        ];

        // Header
        $headers = [
            'Content-Type' => 'application/json',
            'Authorization' => 'Basic ZGFyd2luYm94c3R1ZGlvOkRCc3R1ZGlvMTIzNDUh'
        ];

        try {
            Log::info('Sending request to API', ['url' => $url, 'data' => $data]); // Logging request details

            // Request ke API menggunakan Laravel Http Client
            $response = Http::withHeaders($headers)->post($url, $data);

            // Check response status
            if ($response->failed()) {
                Log::error('API request failed', ['status' => $response->status(), 'response' => $response->body()]);
                return response()->json(['message' => 'Failed to fetch employees data'], 500);
            }

            // Parse response
            $employees = $response->json('employee_data');

            $number_data = 0;

            Log::info('API response received', ['employee_count' => count($employees)]);

            // Simpan data ke database
            foreach ($employees as $employee) {
                $existingEmployee = Employee::where('employee_id', $employee['employee_id'])->first();
    
                if ($existingEmployee) {
                    // Convert the `deleted_at` to date format
                    $deletedAtDate = $existingEmployee->deleted_at ? date('Y-m-d', strtotime($existingEmployee->deleted_at)) : null;
                    
                    if ($deletedAtDate !== $employee['date_of_exit']) {
                        
                        DB::table('employees')
                        ->where('employee_id', $employee['employee_id'])
                        ->update([
                            'deleted_at' => $employee['date_of_exit'] . ' 00:00:00',
                            'email' => $existingEmployee->email . '_terminate',
                        ]);
                        DB::table('users')
                        ->where('employee_id', $employee['employee_id'])
                        ->update([
                            'email' => $existingEmployee->email . '_terminate',
                        ]);
                        $number_data++;
                    }
                }
            }

            Log::info('Inactive Employees data successfully saved', ['saved_count' => $number_data]);

            return response()->json(['message' => $number_data.' Inactive Employees data successfully saved']);
        } catch (\Exception $e) {
            Log::error('Exception occurred in EmployeeInactive method', ['error' => $e->getMessage()]);
            return response()->json(['message' => 'An error occurred: '.$e->getMessage()], 500);
        }
    }
    public function fetchAndStoreEmployees()
    {
        ProcessEmployeeData::dispatch([0, 1801, 3601, 5401]);
        // ProcessEmployeeData::dispatch([3601, 5401]);

        return response()->json(['message' => 'Jobs dispatched successfully']);
    }
    public function updateEmployeeAccessMenu()
    {
        $today = Carbon::today()->format('Y-m-d');

        // Get schedules with start_date or end_date equals today
        $schedules = DB::table('schedules')
            ->where(function($query) use ($today) {
                $query->where('start_date', $today)
                      ->orWhere(DB::raw('DATE_ADD(end_date, INTERVAL 1 DAY)'), $today);
            })
            ->whereNull('deleted_at')
            ->get();

            Log::info('Schedules fetched', ['count' => $schedules]);
            Log::info('Today', ['date' => $today]);
            foreach ($schedules as $schedule) {
                if($schedule->event_type<>'masterschedulepa'){
                    if ($schedule->start_date == $today) {
                        // Update employees' access_menu to {"goals":1}
                        $this->updateEmployees($schedule, 1);
                    }
                    
                    //if ($schedule->end_date == $today) {
                    if (Carbon::parse($schedule->end_date)->addDay()->format('Y-m-d') == $today) {
                        // Update employees' access_menu to {"goals":0}
                        $this->updateEmployees($schedule, 0);
                    }
                }
            }

        return 'Employee access menu updated successfully.';
    }
    protected function updateEmployees($schedule, $accessMenu)
    {
        // $query = DB::table('employees');
        $query = Employee::query();
        $querypa = EmployeeAppraisal::query();

        if ($schedule->employee_type) {
            $query->whereIn('employee_type', explode(',', $schedule->employee_type));
            $querypa->whereIn('employee_type', explode(',', $schedule->employee_type));
        }

        if ($schedule->bisnis_unit) {
            $query->whereIn('group_company', explode(',', $schedule->bisnis_unit));
            $querypa->whereIn('group_company', explode(',', $schedule->bisnis_unit));
        }

        if ($schedule->company_filter) {
            $query->whereIn('contribution_level_code', explode(',', $schedule->company_filter));
            $querypa->whereIn('contribution_level_code', explode(',', $schedule->company_filter));
        }

        if ($schedule->location_filter) {
            $query->whereIn('work_area_code', explode(',', $schedule->location_filter));
            $querypa->whereIn('work_area_code', explode(',', $schedule->location_filter));
        }

        if ($schedule->last_join_date) {
            $query->where('date_of_joining', '<=', $schedule->last_join_date);
            $querypa->where('date_of_joining', '<=', $schedule->last_join_date);
        }

        if ($schedule->start_join_date) {
            $query->where('date_of_joining', '>=', $schedule->start_join_date);
            $querypa->where('date_of_joining', '>=', $schedule->start_join_date);
        }

        // Command ini jalan tiap menit. Dulu setiap baris di-UPDATE ulang
        // (plus satu baris log per karyawan) walaupun access_menu-nya sudah
        // benar, jadi pada hari start/end schedule ribuan baris ditulis ulang
        // setiap menit. Sekarang hanya baris yang nilainya berubah yang ditulis.
        $updated = 0;

        if($schedule->event_type=='goals'){
            foreach ($query->select('id', 'access_menu')->cursor() as $employee) {

                $accessMenuJson = json_decode($employee->access_menu, true) ?? [];

                if (($accessMenuJson['goals'] ?? null) == $accessMenu && ($accessMenuJson['doj'] ?? null) == 1) {
                    continue;
                }

                $accessMenuJson['goals'] = $accessMenu;
                $accessMenuJson['doj'] = 1;
    
                DB::table('employees')
                    ->where('id', $employee->id)
                    ->update([
                        'access_menu' => json_encode($accessMenuJson),
                        'updated_at' => Carbon::now()  // Update the updated_at column
                    ]);

                $updated++;
            }
        }else if($schedule->event_type=='schedulepa'){
            // Schedule berakhir: jangan tutup karyawan yang masih dicakup Schedule PA lain.
            $stillCovered = $accessMenu ? collect() : PaScheduleAccess::coveredEmployeeIds();

            foreach ($querypa->select('id', 'employee_id', 'access_menu')->cursor() as $employee) {
                if ($stillCovered->has($employee->employee_id)) {
                    continue;
                }

                $accessMenuJson = json_decode($employee->access_menu, true) ?? [];

                if (($accessMenuJson['accesspa'] ?? null) == 1
                    // Strict: "1" (string) tidak cocok dengan whereJsonContains(createpa => 1)
                    && ($accessMenuJson['createpa'] ?? null) === $accessMenu
                    && ($accessMenuJson['review360'] ?? null) == $schedule->review_360) {
                    continue;
                }

                $accessMenuJson['accesspa'] = 1;
                $accessMenuJson['createpa'] = $accessMenu;
                $accessMenuJson['review360'] = $schedule->review_360;
    
                // employees_pa adalah view; access_menu PA disimpan di employee_pa_profiles.
                EmployeePaProfile::writeFor((string) $employee->employee_id, [
                    'access_menu' => json_encode($accessMenuJson),
                ]);

                $updated++;
            }
        }

        if ($updated > 0) {
            Log::info('Scheduled access_menu updated.', ['schedule_id' => $schedule->id, 'event_type' => $schedule->event_type, 'rows' => $updated]);
        }
    }

    function getEmployeeFromWA($id) {
        try {
            // Validate the input to ensure it's a valid phone number format
            
            $id = preg_replace('/^(62|0)/', '', $id); // remove starting 62 or 0

            if (!preg_match('/^\+?[0-9]{10,15}$/', $id)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid phone number format.'
                ], 400);
            }

            $employees = employee::select('fullname', 'employee_id', 'designation_name', 'date_of_joining', 'unit', 'company_name', 'group_company', 'employee_type')
                ->where('whatsapp_number', 'like', '%' . $id)
                ->orWhere('personal_mobile_number', 'like', '%' . $id)
                ->first();

            if ($employees) {
                return response()->json([
                    'status' => 'success',
                    'data' => $employees
                ]);    
            }

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'An error occurred: '.$e->getMessage()
            ], 500);
        }    
    }
}
