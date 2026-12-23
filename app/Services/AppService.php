<?php

namespace App\Services;

use App\Models\AppraisalContributor;
use App\Models\ApprovalLayer;
use App\Models\ApprovalLayerAppraisal;
use App\Models\ApprovalRequest;
use App\Models\ApprovalSnapshots;
use App\Models\Assignment;
use App\Models\Calibration;
use App\Models\Employee;
use App\Models\Goal;
use App\Models\EmployeeAppraisal;
use App\Models\Flow;
use App\Models\FormGroupAppraisal;
use App\Models\KpiUnits;
use App\Models\MasterCalibration;
use App\Models\MasterRating;
use App\Models\MasterWeightage;
use App\Models\Schedule;
use App\Support\Propose360Assignment;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

use stdClass;

class AppService
{
    /**
     * Cache periode per request.
     *
     * Method periode di bawah dipanggil berkali-kali dalam satu request:
     * AppServiceProvider::boot() (setiap request, termasuk yang tidak butuh),
     * NotificationMiddleware, lalu lagi di controller. Semuanya menanyakan
     * baris 'schedules' yang sama. Cache statis di sini membuatnya cukup
     * sekali query per request.
     *
     * @var array<string, mixed>
     */
    private static array $periodCache = [];

    /**
     * Hasil checkFlowAccess / checkKpiUnit per request. Sidebar memanggilnya
     * di setiap render halaman; key-nya memuat employee_id supaya aman di
     * worker yang hidup lama.
     *
     * @var array<string, bool>
     */
    private static array $accessCache = [];

    /**
     * Data master yang dibaca berulang kali per baris di layar rating,
     * kalibrasi dan export (convertRating, formGroupAppraisal). Isinya jarang
     * berubah, jadi cukup sekali query per request.
     *
     * @var array<string, mixed>
     */
    private static array $masterCache = [];

    /**
     * Lama (detik) badge notifikasi di sidebar di-cache per user. Aksi milik
     * user itu sendiri (POST/PUT/DELETE) langsung menghapus cache-nya, lihat
     * NotificationMiddleware; perubahan dari user lain terlihat paling lambat
     * setelah TTL ini.
     */
    public const NOTIFICATION_CACHE_TTL = 60;

    /**
     * Kosongkan cache periode. Dipakai di test dan di queue worker yang
     * hidup lama, supaya perubahan schedule tetap terbaca.
     */
    public static function flushPeriodCache(): void
    {
        self::$periodCache = [];
        self::$weightageCache = [];
        self::$accessCache = [];
        self::$masterCache = [];
    }

    private function rememberPeriod(string $key, callable $resolver)
    {
        if (! array_key_exists($key, self::$periodCache)) {
            self::$periodCache[$key] = $resolver();
        }

        return self::$periodCache[$key];
    }

    /**
     * Cache MasterWeightage per (group_company, period).
     *
     * @var array<string, \App\Models\MasterWeightage|null>
     */
    private static array $weightageCache = [];

    /**
     * Baris MasterWeightage untuk satu group company + periode.
     *
     * Dulu di-query ulang untuk SETIAP karyawan yang diproses
     * (combineFormData dipanggil per baris di layar appraisal task), padahal
     * hasilnya sama dan baris di tabel ini cuma sedikit. LIKE '%..%' juga
     * tidak bisa pakai index, jadi mengulanginya mahal.
     */
    public function masterWeightageFor(?string $groupCompany, $period)
    {
        $key = $groupCompany.'|'.$period;

        if (! array_key_exists($key, self::$weightageCache)) {
            self::$weightageCache[$key] = MasterWeightage::where('group_company', 'LIKE', '%'.$groupCompany.'%')
                ->where('period', $period)
                ->first();
        }

        return self::$weightageCache[$key];
    }

    private function rememberMaster(string $key, callable $resolver)
    {
        if (! array_key_exists($key, self::$masterCache)) {
            self::$masterCache[$key] = $resolver();
        }

        return self::$masterCache[$key];
    }

    public function formGroupAppraisal($employee_id, $form_name)
    {
        // withTrashed: karyawan yang resign tetap tampil di periode tempat datanya ada
        // (lihat EmployeeAppraisal::scopeInPeriod), jadi form group-nya tetap harus ketemu.
        // Tanpa ini satu karyawan resign menggagalkan seluruh export Appraisal Details.
        $employee = EmployeeAppraisal::withTrashed()->select('employee_id', 'group_company', 'job_level', 'company_name', 'work_area_code')->where('employee_id', $employee_id)->first();

        // Dipanggil per karyawan di layar rating/kalibrasi dan export; daftar
        // form group-nya sama untuk semua karyawan, jadi cukup diambil sekali
        // (3 query: form group + formAppraisals + rating) per request.
        $data = $this->rememberMaster('form_group:'.$form_name, fn () => json_decode(
            FormGroupAppraisal::with(['formAppraisals', 'rating'])->where('name', $form_name)->get(),
            true
        ));

        $criteria = [
            "job_level" => $employee->job_level,
            "work_area" => $employee->work_area_code,
            "group_company" => $employee->group_company,
        ];

        $filteredData = $this->filterByRestrict($data, $criteria);
        
        return [
            'status' => 'success',
            'data' => array_values($filteredData)[0] ?? []
        ];
    }

    private function filterByRestrict($data, $criteria) {
        return array_filter($data, function ($item) use ($criteria) {
            $restrict = $item['restrict'];
    
            // Check each criterion
            $jobLevelMatch = empty($restrict['job_level']) || 
            (isset($criteria['job_level']) && in_array($criteria['job_level'], $restrict['job_level']));
            $workAreaMatch = empty($restrict['work_area']) || 
            (isset($criteria['work_area']) && in_array($criteria['work_area'], $restrict['work_area']));
            $companyMatch = empty($restrict['company_name']) || 
                            (isset($criteria['company_name']) && in_array($criteria['company_name'], $restrict['company_name']));
            $groupCompanyMatch = empty($restrict['group_company']) || 
            (isset($criteria['group_company']) && in_array($criteria['group_company'], $restrict['group_company']));
    
            // Return true if all criteria match
            return $jobLevelMatch && $workAreaMatch && $companyMatch && $groupCompanyMatch;
        });
    }

    // Function to calculate the average score
    public function averageScore($formData)
    {
        $totalScore = 0;
        $totalCount = 0;
        foreach ($formData as $key => $section) {
            if (!is_array($section)) {
                continue;
            }

            foreach ($section as $subSection) {
                if (!is_array($subSection) || !array_key_exists('score', $subSection)) {
                    continue;
                }

                $score = $subSection['score'];

                // Only include numeric scores; skip null or non-numeric values
                if (is_numeric($score)) {
                    $totalScore += (float) $score;
                    $totalCount++;
                }
            }
        }

        if ($totalCount === 0) {
            return 0; // Prevent division by zero and avoid counting nulls
        }

        return $totalScore / $totalCount;
    }
    

    public function evaluate($achievement, $target, $type)
    {
        // 🔹 NORMALISASI TIPE DATA (INT / STRING → FLOAT)
        $achievement = is_numeric($achievement)
            ? (float) $achievement
            : (float) preg_replace('/[^0-9.\-]/', '', (string) $achievement);
    
        $target = is_numeric($target)
            ? (float) $target
            : (float) preg_replace('/[^0-9.\-]/', '', (string) $target);
    
        $type = strtolower(trim($type));
    
        switch ($type) {
    
            case 'higher better':
                if ($target == 0.0) {
                    return $achievement > 0 ? 100 : 0;
                }
    
                return ($achievement / $target) * 100;
    
            case 'lower better':
                if ($target == 0.0) {
                    return $achievement <= 0 ? 100 : 0;
                }
    
                if ($achievement <= 0) {
                    return 100;
                }
    
                return (2 - ($achievement / $target)) * 100;
    
            case 'exact value':
                return abs($achievement - $target) < 0.000001 ? 100 : 0;
    
            default:
                throw new Exception('Invalid type: ' . $type);
        }
    }


    public function conversion($evaluate) {
        if ($evaluate < 60) {
            return 1;
        } elseif ($evaluate >= 60 && $evaluate < 95) {
            return 2;
        } elseif ($evaluate >= 95 && $evaluate <= 100) {
            return 3;
        } elseif ($evaluate > 100 && $evaluate <= 120) {
            return 4;
        } else {
            return 5;
        }
    }

    public function combineFormData($appraisalData, $goalData, $typeWeightage360, $employeeData, $period) {
        
        $weightageData = $this->masterWeightageFor($employeeData->group_company, $period);

        if (!$weightageData) {
            throw new Exception('Weightage data not found for the specified group company and period.');
        }

        $totalKpiScore = 0; // Initialize the total score
        $totalCultureScore = 0; // Initialize the total score
        $totalLeadershipScore = 0; // Initialize the total score
        $totalTechnicalScore = 0; // Initialize the total score
        $cultureAverageScore = 0; // Initialize Culture average score
        $leadershipAverageScore = 0; // Initialize Culture average score
        $technicalAverageScore = 0;
        
        $jobLevel = $employeeData->job_level;
        
        $appraisalDatas = $appraisalData;
        

        if (!empty($appraisalDatas['formData']) && is_array($appraisalDatas['formData'])) {
            foreach ($appraisalDatas['formData'] as &$form) {
                if ($form['formName'] === "KPI") {
                    foreach ($form as $key => &$entry) {
                         if (!is_numeric($key)) {
                                continue;
                            }
                        if (is_array($entry) && isset($goalData[$key])) {
                            $entry = array_merge($entry, $goalData[$key]);

                            // Adding "percentage" key
                            if (isset($entry['achievement'], $entry['target'], $entry['type'])) {
                                $entry['percentage'] = $this->evaluate(
                                    $entry['achievement'],
                                    $entry['target'],
                                    $entry['type']
                                );
                    
                                $entry['conversion'] = $this->conversion($entry['percentage']);
                                $entry['final_score'] = $entry['conversion'] * $entry['weightage'] / 100;
                    
                                $totalKpiScore += $entry['final_score'];
                            }
                        }
                    }
                } elseif ($form['formName'] === "Culture") {
                    // Calculate average score for Culture form
                    $cultureAverageScore = $this->averageScore($form);
                    } elseif ($form['formName'] === "Leadership") {
                        // Calculate average score for Culture form
                        $leadershipAverageScore = $this->averageScore($form);
                } elseif ($form['formName'] === "Technical") {
                    // Calculate average score for Culture form
                    $technicalAverageScore = $this->averageScore($form);
                }
                
            }
        } else {
            // Handle the case where formData is null or not an array
            $appraisalDatas['formData'] = []; // Optionally, set to an empty array
        }
        
        
        $weightageContent = json_decode($weightageData->form_data, true);
        
        $kpiWeightage = 0;
        $cultureWeightage = 0;
        $leadershipWeightage = 0;
        $technicalWeightage = 0;

        foreach ($weightageContent as $item) {

            if (in_array($jobLevel, $item['jobLevel'])) {
                foreach ($item['competencies'] as $competency) {

                    $employeeWeightage = 0;

                    if (isset($competency['weightage360'])) {
                        foreach ($competency['weightage360'] as $weightage360) {
                            if (isset($weightage360[$typeWeightage360])) {
                                $employeeWeightage += $weightage360[$typeWeightage360];
                            }
                        }
                    }

                    switch ($competency['competency']) {
                        case 'KPI':
                            $kpiWeightage = $competency['weightage'];
                            $kpiWeightage360 = $employeeWeightage;
                            break;
                        case 'Culture':
                            $cultureWeightage = $competency['weightage'];
                            $cultureWeightage360 = $employeeWeightage;
                            break;
                        case 'Leadership':
                            $leadershipWeightage = $competency['weightage'];
                            $leadershipWeightage360 = $employeeWeightage;
                            break;
                        case 'Technical':
                            $technicalWeightage = $competency['weightage'];
                            $technicalWeightage360 = $employeeWeightage;
                            break;
                    }
                }
                break; // Exit after processing the relevant job level
            }
        }
        
        $appraisalDatas['kpiWeightage360'] = $kpiWeightage360; // get KPI 360 weightage
        $appraisalDatas['cultureWeightage360'] = $cultureWeightage360 / 100; // get Culture 360 weightage
        $appraisalDatas['leadershipWeightage360'] = $leadershipWeightage360 / 100; // get Leadership 360 weightage
        $appraisalDatas['technicalWeightage360'] = $technicalWeightage360 / 100; // get Technical 360 weightage

        $appraisalDatas['cultureWeightage'] = $cultureWeightage; // get KPI Final Score
        $appraisalDatas['leadershipWeightage'] = $leadershipWeightage; // get KPI Final Score
        $appraisalDatas['technicalWeightage'] = $technicalWeightage; // get KPI Final Score
        
        // Add the total scores to the appraisalData
        $appraisalDatas['totalKpiScore'] = round($totalKpiScore, 2); // get KPI Final Score
        $appraisalDatas['totalCultureScore'] = round($cultureAverageScore, 2); // get KPI Final Score
        $appraisalDatas['totalLeadershipScore'] = round($leadershipAverageScore, 2); // get KPI Final Score
        $appraisalDatas['totalTechnicalScore'] = round($technicalAverageScore, 2);
        $appraisalDatas['cultureScore360'] = $cultureAverageScore * $cultureWeightage360 / 100; // get KPI Final Score
        $appraisalDatas['leadershipScore360'] = $leadershipAverageScore * $leadershipWeightage360 / 100; // get KPI Final Score
        $appraisalDatas['technicalScore360'] = $technicalAverageScore * $technicalWeightage360 / 100; // get KPI Final Score
        $appraisalDatas['cultureAverageScore'] = ($cultureAverageScore * $cultureWeightage / 100) * $appraisalDatas['cultureWeightage360']; // get Culture Average Score
        $appraisalDatas['leadershipAverageScore'] = ($leadershipAverageScore * $leadershipWeightage / 100) * $appraisalDatas['leadershipWeightage360']; // get Leadership Average Score
        $appraisalDatas['technicalAverageScore'] = ($technicalAverageScore * $technicalWeightage / 100) * $appraisalDatas['technicalWeightage360']; // get Technical Average Score
        
        $appraisalDatas['kpiScore'] = round($totalKpiScore * $kpiWeightage / 100, 2) ; // get KPI Final Score
        $appraisalDatas['cultureScore'] = round($cultureAverageScore * $cultureWeightage / 100, 2); // get KPI Final Score
        $appraisalDatas['leadershipScore'] = round($leadershipAverageScore  * $leadershipWeightage / 100, 2); // get KPI Final Score
        $appraisalDatas['technicalScore'] = round($technicalAverageScore  * $technicalWeightage / 100, 2);

        $scores = [$totalKpiScore,$cultureAverageScore,$leadershipAverageScore,$technicalAverageScore];
        // get KPI Final Score

        $appraisalDatas['totalScore'] =  $appraisalDatas['kpiScore'] + $appraisalDatas['cultureScore'] + $appraisalDatas['leadershipScore'] + $appraisalDatas['technicalScore']; // Update

        $appraisalDatas['contributorRating'] = $appraisalDatas['totalScore']; // old

        return $appraisalDatas;
    }

    public function combineSummaryFormData($appraisalData, $goalData, $employeeData, $period) {

        $totalKpiScore = 0; // Initialize the total score
        $totalCultureScore = 0; // Initialize the total score
        $totalLeadershipScore = 0; // Initialize the total score
        $totalTechnicalScore = 0; // Initialize the total score
        $cultureAverageScore = 0; // Initialize Culture average score
        $leadershipAverageScore = 0; // Initialize Culture average score
        $technicalAverageScore = 0; // Initialize Culture average score

        $jobLevel = $employeeData->job_level;

        $weightageData = $this->masterWeightageFor($employeeData->group_company, $period);

        if (!$weightageData) {
            throw new Exception('Weightage data not found for the specified group company and period.');
        }

        $result = $this->averageScores($appraisalData['calculated_data']);

        foreach ($result as $appraisalDatas) {

            if (!empty($appraisalDatas['formData']) && is_array($appraisalDatas['formData'])) {

        
            foreach ($appraisalDatas['formData'] as $form) {
                if ($form['formName'] === "Culture") {
                // Calculate average score for Culture form
                $cultureAverageScore = $this->averageScore($form);
                } elseif ($form['formName'] === "Leadership") {
                // Calculate average score for Leadership form
                $leadershipAverageScore = $this->averageScore($form);
                } elseif ($form['formName'] === "Technical") {
                // Calculate average score for Technical form
                $technicalAverageScore = $this->averageScore($form);
                }
            }

            
            // Sum the culture and leadership scores across all contributor types
            $totalCultureScore += $cultureAverageScore;
            $totalLeadershipScore += $leadershipAverageScore;
            $totalTechnicalScore += $technicalAverageScore;

            } else {
            // Handle the case where formData is null or not an array
            $appraisalDatas['formData'] = []; // Optionally, set to an empty array
            }
            
            $weightageContent = json_decode($weightageData->form_data, true);
        
            $kpiWeightage = 0;
            $cultureWeightage = 0;
            $leadershipWeightage = 0;
            $technicalWeightage = 0;
        
            foreach ($weightageContent as $item) {
            if (in_array($jobLevel, $item['jobLevel'])) {
                foreach ($item['competencies'] as $competency) {
                $employeeWeightage = 0;
        
                if (isset($competency['weightage360'])) {
                    foreach ($competency['weightage360'] as $weightage360) {
                    if (isset($weightage360[$appraisalDatas['contributor_type']])) {
                        $employeeWeightage += $weightage360[$appraisalDatas['contributor_type']];
                    }
                    }
                }
        
                switch ($competency['competency']) {
                    case 'KPI':
                    $kpiWeightage = $competency['weightage'];
                    $kpiWeightage360 = $employeeWeightage;
                    break;
                    case 'Culture':
                    $cultureWeightage = $competency['weightage'];
                    $cultureWeightage360 = $employeeWeightage;
                    break;
                    case 'Leadership':
                    $leadershipWeightage = $competency['weightage'];
                    $leadershipWeightage360 = $employeeWeightage;
                    break;
                    case 'Technical':
                    $technicalWeightage = $competency['weightage'];
                    $technicalWeightage360 = $employeeWeightage;
                    break;
                }
                }
                break; // Exit after processing the relevant job level
            }
            }
        }

        
        // Calculate the average result of $totalCultureScore
        $totalCultureScore = $totalCultureScore / count($result);
        $totalLeadershipScore = $totalLeadershipScore / count($result);
        $totalTechnicalScore = $totalTechnicalScore / count($result);

        $appraisalDatas = $appraisalData['summary'];
        
        if (!empty($appraisalDatas['formData']) && is_array($appraisalDatas['formData'])) {
            foreach ($appraisalDatas['formData'] as &$form) {
                if ($form['formName'] === "KPI") {
                    foreach ($form as $key => &$entry) {
                        if (is_array($entry) && isset($goalData[$key])) {
                            $entry = array_merge($entry, $goalData[$key]);
        
                            // Adding "percentage" key
                            if (isset($entry['achievement'], $entry['target'], $entry['type'])) {
                                $entry['percentage'] = $this->evaluate($entry['achievement'], $entry['target'], $entry['type']);
                                $entry['conversion'] = $this->conversion($entry['percentage']);
                                $entry['final_score'] = $entry['conversion'] * $entry['weightage'] / 100;
        
                                // Add the final_score to the total score
                                $totalKpiScore += $entry['final_score'];
                            }
                        }
                    }
                }
            }
        } else {
            // Handle the case where formData is null or not an array
            $appraisalDatas['formData'] = []; // Optionally, set to an empty array
        }
        
        $appraisalDatas['kpiWeightage360'] = $kpiWeightage360; // get KPI 360 weightage
        $appraisalDatas['cultureWeightage360'] = $cultureWeightage360 / 100; // get Culture 360 weightage
        $appraisalDatas['leadershipWeightage360'] = $leadershipWeightage360 / 100; // get Leadership 360 weightage
        $appraisalDatas['technicalWeightage360'] = $technicalWeightage360 / 100; // get Leadership 360 weightage
        
        // Add the total scores to the appraisalData
        $appraisalDatas['totalKpiScore'] = round($totalKpiScore, 2); // get KPI Final Score
        $appraisalDatas['totalCultureScore'] = round($totalCultureScore, 2); // get KPI Final Score
        // $appraisalDatas['totalCultureScore'] = round($cultureAverageScore * $cultureWeightage / 100 , 2); // get KPI Final Score
        $appraisalDatas['totalLeadershipScore'] = round($totalLeadershipScore, 2); // get KPI Final Score
        $appraisalDatas['totalTechnicalScore'] = round($totalTechnicalScore, 2); // get KPI Final Score
        // $appraisalDatas['totalLeadershipScore'] = round($leadershipAverageScore * $leadershipWeightage / 100 , 2); // get KPI Final Score
        $appraisalDatas['cultureScore360'] = $cultureAverageScore * $cultureWeightage360 / 100; // get KPI Final Score
        $appraisalDatas['leadershipScore360'] = $leadershipAverageScore * $leadershipWeightage360 / 100; // get KPI Final Score
        $appraisalDatas['technicalScore360'] = $technicalAverageScore * $technicalWeightage360 / 100; // get KPI Final Score
        $appraisalDatas['cultureAverageScore'] = ($cultureAverageScore * $cultureWeightage / 100) * $appraisalDatas['cultureWeightage360']; // get Culture Average Score
        $appraisalDatas['leadershipAverageScore'] = ($leadershipAverageScore * $leadershipWeightage / 100) * $appraisalDatas['leadershipWeightage360']; // get Leadership Average Score
        $appraisalDatas['technicalAverageScore'] = ($technicalAverageScore * $technicalWeightage / 100) * $appraisalDatas['technicalWeightage360']; // get Technical Average Score

        
        $appraisalDatas['kpiScore'] = $totalKpiScore * $kpiWeightage / 100; // get KPI Final Score
        $appraisalDatas['cultureScore'] = $totalCultureScore * $cultureWeightage / 100; // get KPI Final Score
        $appraisalDatas['leadershipScore'] = $totalLeadershipScore  * $leadershipWeightage / 100; // get KPI Final Score
        $appraisalDatas['technicalScore'] = $totalTechnicalScore  * $technicalWeightage / 100; // get KPI Final Score

        $scores = [$totalKpiScore,$cultureAverageScore,$leadershipAverageScore,$totalTechnicalScore];
        // get KPI Final Score

        $appraisalDatas['totalScore'] =  round($appraisalDatas['kpiScore'] + $appraisalDatas['cultureScore'] + $appraisalDatas['leadershipScore'] + $appraisalDatas['technicalScore'], 2); // Update

        $appraisalDatas['contributorRating'] = $appraisalDatas['totalScore'];
    
        return $appraisalDatas;
    }

    function averageScores(array $data): array
    {
        // Group data by contributor_type
        $groupedData = [];
        foreach ($data as $entry) {
            $contributorType = $entry['contributor_type'];
            $groupedData[$contributorType][] = $entry;
        }

        $result = [];
        foreach ($groupedData as $contributorType => $entries) {
            // Clone the structure from the first entry
            $mergedEntry = $entries[0];
            $mergedEntry['formData'] = [];

            foreach ($entries[0]['formData'] as $index => $formData) {
                $mergedFormData = $formData;
                $mergedFormData[0] = [];

                // Ensure the current formData is properly structured
                if (!isset($formData[0]) || !is_array($formData[0])) {
                    continue;
                }

                // Calculate averages for all scores in the same index
                foreach ($formData[0] as $scoreIndex => $scoreData) {
                    // Ensure the scoreData has the expected structure
                    if (!isset($scoreData['score']) || !is_numeric($scoreData['score'])) {
                        continue;
                    }

                    $totalScore = 0;
                    $count = 0;

                    foreach ($entries as $entry) {
                        // Validate structure before accessing
                        if (isset($entry['formData'][$index][0][$scoreIndex]['score']) &&
                            is_numeric($entry['formData'][$index][0][$scoreIndex]['score'])) {
                            $totalScore += $entry['formData'][$index][0][$scoreIndex]['score'];
                            $count++;
                        }
                    }

                    // Avoid division by zero
                    if ($count > 0) {
                        $mergedFormData[0][$scoreIndex] = [
                            'score' => $totalScore / $count,
                        ];
                    }
                }

                // Push merged form data
                $mergedEntry['formData'][] = $mergedFormData;
            }

            $result[] = $mergedEntry;
        }

        return $result;
    }

    // Function to merge scores
    function mergeScores($formData, $filteredFormData) {
        foreach ($formData['formData'] as $formData) {
            $formName = $formData['formName'];
            foreach ($filteredFormData as &$section) {
                if ($section['name'] === $formName) {
                    foreach ($formData as $key => $value) {
                        if (is_numeric($key)) {
                            if (isset($value['score'])) {
                                foreach ($value['score'] as $scoreIndex => $scoreValue) {
                                    if (isset($section['data'][$key]['score'][$scoreIndex])) {
                                        $section['data'][$key]['score'][$scoreIndex] += $scoreValue;
                                    } else {
                                        $section['data'][$key]['score'][$scoreIndex] = $scoreValue;
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
        return $filteredFormData;
    }

    function formatDate($date)
    {
        // Parse the date using Carbon
        $carbonDate = Carbon::parse($date);

        // Check if the date is today
        if ($carbonDate->isToday()) {
            return 'Today ' . $carbonDate->format('ga');
        } else {
            return $carbonDate->format('d M Y');
        }
    }

    private function mergeFormData(array $formDataSets)
    {
        $mergedData = [];

        foreach ($formDataSets as $formData) {
            foreach ($formData['formData'] as $form) {

                $formName = $form['formName'];

                // Check if formName already exists in the merged data
                $existingFormIndex = collect($mergedData)->search(function ($item) use ($formName) {
                    return $item['formName'] === $formName;
                });

                if ($existingFormIndex !== false) {
                    // Merge scores for the existing form
                    foreach ($form as $key => $scores) {
                        if (is_numeric($key)) {
                            $mergedData[$existingFormIndex][$key] = array_merge($mergedData[$existingFormIndex][$key] ?? [], $scores);
                        }
                    }
                } else {
                    // Add the form to the merged data
                    $mergedData[] = $form;
                }
            }
        }

        return [
            'formGroupName' => 'Appraisal Form',
            'formData' => $mergedData
        ];

    }

    function suggestedRating($id, $formId)
    {
        try {

            $datasQuery = AppraisalContributor::with(['employee'])->where('appraisal_id', $formId);
                // Penilaian 360 karyawan di luar assignment tidak ikut skor.
                $datas = \App\Support\Propose360Assignment::dropIneligible360($datasQuery->get());

                $checkSnapshot = ApprovalSnapshots::where('form_id', $formId)->where('created_by', $datas->first()->employee->id)
                    ->orderBy('created_at', 'desc');

                // Check if `datas->first()->employee->id` exists
                if ($checkSnapshot) {
                    $query = $checkSnapshot;
                }else{
                    $query = ApprovalSnapshots::where('form_id', $formId)
                    ->orderBy('created_at', 'asc');
                }
                
                $employeeForm = $query->first();

                $data = [];
                $appraisalDataCollection = [];
                $goalDataCollection = [];

                $formGroupContent = $this->formGroupAppraisal($datas->first()->employee_id, 'Appraisal Form');
                
                if (!$formGroupContent) {
                    $appraisalForm = ['data' => ['formData' => []]];
                } else {
                    $appraisalForm = $formGroupContent;
                }
                
                $cultureData = $this->getDataByName($appraisalForm['data']['form_appraisals'], 'Culture') ?? [];
                $leadershipData = $this->getDataByName($appraisalForm['data']['form_appraisals'], 'Leadership') ?? [];
                $technicalData = $this->getDataByName($appraisalForm['data']['form_appraisals'], 'Technical') ?? [];
                
                
                if($employeeForm){

                    // Create data item object
                    $dataItem = new stdClass();
                    $dataItem->request = $employeeForm;
                    $dataItem->name = $employeeForm->name;
                    $dataItem->goal = $employeeForm->goal;
                    $data[] = $dataItem;
    
                    // Get appraisal form data for each record
                    $appraisalData = [];
                    
                    if ($employeeForm->form_data) {
                        $appraisalData = json_decode($employeeForm->form_data, true);
                        $contributorType = $employeeForm->contributor_type;
                        $appraisalData['contributor_type'] = 'employee';
                    }
    
                    // Get goal form data for each record
                    $goalData = [];
                    if ($employeeForm->goal && $employeeForm->goal->form_data) {
                        $goalData = json_decode($employeeForm->goal->form_data, true);
                        $goalDataCollection[] = $goalData;
                    }
                    
                    // Combine the appraisal and goal data for each contributor
                    $employeeData = $employeeForm->employee; // Get employee data
            
                    $formData[] = $appraisalData;

                }
                
                foreach ($datas as $request) {

                    // Create data item object
                    $dataItem = new stdClass();
                    $dataItem->request = $request;
                    $dataItem->name = $request->name;
                    $dataItem->goal = $request->appraisal->goal;
                    $data[] = $dataItem;
                    
                    // Get appraisal form data for each record
                    $appraisalData = [];

                    if ($request->form_data) {
                        $appraisalData = json_decode($request->form_data, true);
                        $contributorType = $request->contributor_type;
                        $appraisalData['contributor_type'] = $contributorType;
                    }

                    // Get goal form data for each record
                    $goalData = [];
                    if ($request->appraisal->goal && $request->appraisal->goal->form_data) {
                        $goalData = json_decode($request->appraisal->goal->form_data, true);
                        $goalDataCollection[] = $goalData;
                    }
                    
                    // Combine the appraisal and goal data for each contributor
                    $employeeData = $request->employee; // Get employee data
            
                    $formData[] = $appraisalData;

                }

                $jobLevel = $employeeData->job_level;

                $weightageData = $this->masterWeightageFor($employeeData->group_company, $request->period);
                            
                $weightageContent = json_decode($weightageData->form_data, true);
                
                $result = $this->appraisalSummary($weightageContent, $formData, $employeeData->employee_id, $jobLevel);                
                
                $formData = $this->combineSummaryFormData($result, $goalData, $employeeData, $request->period);

                if (isset($formData['totalKpiScore'])) {
                    $formData['kpiScore'] = round($formData['kpiScore'], 2);
                    $formData['cultureScore'] = round($formData['cultureScore'], 2);
                    $formData['leadershipScore'] = round($formData['leadershipScore'], 2);
                    $formData['technicalScore'] = round($formData['technicalScore'], 2);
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
                
                $appraisalData = $formData['totalScore'];
            
            return $appraisalData;

        }catch (\Exception $e) {
            // Log the error and return an appropriate message or value
            Log::error('Error calculating suggested rating: ' . $e->getMessage());
            return 0;  // You can also return null or any fallback value as needed
        }

    }

    public function convertRating(float $value, $formID): ?string
    {
        // Dipanggil sampai dua kali per baris di layar rating dan export-nya.
        // Dulu 2 query per panggilan; sekarang master calibration & master
        // rating per group diambil sekali per request lalu dicocokkan di PHP
        // dengan aturan yang sama persis dengan query lamanya.
        if ($value == 0) {
            // If value is 0, get the record with the smallest value
            $condition = $this->rememberMaster('rating:lowest', fn () => MasterRating::orderBy('value', 'asc')->first());

            return $condition ? $condition->parameter : null;
        }

        $formGroup = $this->rememberMaster('calibration:'.$formID, fn () => MasterCalibration::where('id_calibration_group', $formID)->first());

        $ratingGroupId = $formGroup->id_rating_group;

        $ratings = $this->rememberMaster('rating_group:'.$ratingGroupId, fn () => MasterRating::where('id_rating_group', $ratingGroupId)->get());

        $roundedValue = (int) round($value);

        $condition = $ratings
            ->filter(function ($rating) use ($value, $roundedValue) {
                $min = (float) $rating->min_range;
                $max = (float) $rating->max_range;

                return ($min <= $value && $max >= $value)
                    // Use rounded value here
                    || ($min == 0 && $max == 0 && (int) $rating->value === $roundedValue);
            })
            ->sortByDesc(fn ($rating) => (float) $rating->min_range)
            ->first();

        return $condition ? $condition->parameter : null;
    }

    public function processApproval($employee, $approver)
    {
        $currentLayer = ApprovalLayerAppraisal::where('employee_id', $employee)
                        ->where('approver_id', $approver)
                        ->where('layer_type', 'calibrator')
                        ->orderBy('layer', 'asc')
                        ->first();

        $nextLayer = [];
        if ($currentLayer) {
            // Find the next approver in the sequence
            $nextLayer = ApprovalLayerAppraisal::where('employee_id', $employee)
                            ->where('layer', '>', $currentLayer->layer)
                            ->where('layer_type', 'calibrator')
                            ->orderBy('layer', 'asc')
                            ->first();
        }

        return $nextLayer ? [
            'current_approver_id' => $currentLayer->approver_id,
            'next_approver_id' => $nextLayer->approver_id,
            'layer' => $nextLayer->layer,
        ] : null; // null means finish the calibrator layer.

    }

    public function ratingValue($employee, $approver, $period)
    {
        $rating = Calibration::select('appraisal_id','employee_id', 'approver_id', 'rating', 'status', 'period')
                        ->where('employee_id', $employee)
                        ->where('approver_id', $approver)
                        ->where('status', 'Approved')
                        ->where('period', $period)
                        ->first();

        return $rating ? $rating->rating : null; // null means finish the calibrator layer.

    }

    // public function ratingValue($employee, $approver, $period)
    // {

    //     $rating = Calibration::with(['masterCalibration'])
    //                     ->where('employee_id', $employee)
    //                     ->where('approver_id', $approver)
    //                     ->where('status', 'Approved')
    //                     ->where('period', $period)
    //                     ->first();
                        
    //     $id_rating = $rating->masterCalibration->first()->id_rating_group;
        
    //     $ratings = MasterRating::select('parameter', 'value')
    //                 ->where('id_rating_group', $id_rating)
    //                 ->get();
        
    //     $ratingMap = $ratings->pluck('parameter', 'value')->toArray();

    //     $convertedValue = $ratingMap[$rating->rating] ?? null;

    //     return $rating ? $convertedValue : null; // null means finish the calibrator layer.

    // }

    public function ratingAllowedCheck($employeeId)
    {
        // Cari data pada ApprovalLayerAppraisal berdasarkan employee_id
        $approvalLayerAppraisals = ApprovalLayerAppraisal::with(['approver'])->where('employee_id', $employeeId)->where('layer_type', '!=', 'calibrator')->get();

        // Karyawan di luar assignment Propose 360 (mis. job level di luar range)
        // tidak ikut 360: peers/subordinate yang terlanjur diisi admin di Layer
        // Setting tidak boleh membuat statusnya "Pending 360". Hanya penilaian
        // manager yang tetap ditunggu.
        if (\App\Support\Propose360Assignment::excludedFrom360((string) $employeeId)) {
            $approvalLayerAppraisals = $approvalLayerAppraisals->where('layer_type', 'manager')->values();
        }

        // access_menu milik karyawan yang dinilai (sama untuk semua layer). Relasi
        // ApprovalLayerAppraisal->employee tidak menyertakan karyawan soft-deleted
        // (resign/terminate), padahal karyawan itu tetap tampil di Rating periodenya;
        // dulu ->employee->access_menu di sini membuat seluruh halaman Rating gagal.
        $accessMenu = \App\Models\EmployeeAppraisal::withTrashed()
            ->where('employee_id', $employeeId)
            ->value('access_menu');
        $review360 = json_decode($accessMenu ?? '', true) ?: [];

        // Dulu satu query AppraisalContributor per layer; sekarang sekali
        // untuk semua approver karyawan ini.
        $existingContributors = AppraisalContributor::where('employee_id', $employeeId)
            ->whereIn('contributor_id', $approvalLayerAppraisals->pluck('approver_id')->unique()->values())
            ->where('period', $this->appraisalPeriod())
            ->pluck('contributor_id')
            ->flip();
        
        // Simpan data yang tidak ada di AppraisalContributor
        $notFoundData = [];

        // Relasi approver hanya mencari di employees_pa. Approver yang dipilih
        // lewat Layer Setting bisa saja hanya ada di employees (mis. karyawan
        // baru), sehingga approver = null dan ->fullname membuat seluruh
        // halaman Rating gagal. Nama diambil dari employees sebagai cadangan.
        $missingApproverIds = $approvalLayerAppraisals->filter(fn ($l) => ! $l->approver)->pluck('approver_id')->unique()->values();
        $fallbackNames = $missingApproverIds->isEmpty()
            ? collect()
            : Employee::whereIn('employee_id', $missingApproverIds)->pluck('fullname', 'employee_id');

        foreach ($approvalLayerAppraisals as $approvalLayer) {

            // if (!array_key_exists('review360', $review360)) {
            //     $review360['review360'] = 0;
            // }
            
            // Cek apakah kombinasi employee_id dan approver_id tidak ada di AppraisalContributor
            $hasContributed = $existingContributors->has($approvalLayer->approver_id);
            // Jika tidak ditemukan, tambahkan ke notFoundData
            if (! $hasContributed && isset($review360['review360']) && $review360['review360'] == 0) {
                $notFoundData[] = [
                    'employee_id'  => $approvalLayer->employee_id,
                    'approver_id'  => $approvalLayer->approver_id,
                    'approver_name'  => $approvalLayer->approver?->fullname
                        ?? $fallbackNames[$approvalLayer->approver_id]
                        ?? $approvalLayer->approver_id,
                    'layer_type'   => $approvalLayer->layer_type,
                ];
            }
        }
        
        // Jika ada data yang tidak ditemukan di AppraisalContributor, kembalikan datanya
        if (!empty($notFoundData)) {
            return [
                'status' => false,
                'message' => '360 Review incomplete process',
                'data' => $notFoundData
            ];
        }
        
        // Jika semua data ada, kembalikan pesan data lengkap
        return [
            'status' => true,
            'message' => '360 Review completed',
            'data' => $review360['review360'] ?? null,
        ];
    }

    public function goalPeriod()
    {
        return $this->rememberPeriod('goals:latest', fn () => Schedule::where('event_type', 'goals')
            ->orderBy('id', 'desc')
            ->value('schedule_periode'));
    }

    public function goalActivePeriod()
    {
        $today = Carbon::today()->toDateString();

        return $this->rememberPeriod('goals:active:'.$today, fn () => Schedule::where('event_type', 'goals')
            ->where('start_date', '<=', $today)
            ->where('end_date', '>=', $today)
            ->orderBy('id', 'desc')
            ->value('schedule_periode'));
    }

    /**
     * Schedule goals untuk periode tersebut sedang dibuka DAN karyawannya masuk
     * cakupan schedule (per BU / tipe karyawan, tercatat di access_menu).
     * Aturan yang sama dengan Initiate, Import goals atasan dan On Behalf.
     */
    public function goalScheduleOpenFor(?Employee $employee, $period): bool
    {
        $activePeriod = $this->goalActivePeriod();

        if (! $activePeriod || $activePeriod != $period) {
            return false;
        }

        $accessMenu = json_decode($employee->access_menu ?? '', true) ?: [];

        return ! empty($accessMenu['goals']) && ! empty($accessMenu['doj']);
    }

    /**
     * Atasan yang submit goal bawahan (Draft / Sendback) otomatis tercatat sebagai
     * approver, jadi di luar schedule tidak boleh. Pemilik goal tidak dibatasi di sini.
     */
    public function managerGoalEditClosed(Goal $goal, $userEmployeeId): bool
    {
        return $goal->employee_id != $userEmployeeId
            && ! $this->goalScheduleOpenFor(Employee::where('employee_id', $goal->employee_id)->first(), $goal->period);
    }

    /** Ada KPI dengan UoM "Other" tanpa isian satuannya; jangan disimpan karena isian lama ikut terhapus. */
    public function hasEmptyCustomUom($uoms, $customUoms): bool
    {
        foreach ((array) $uoms as $index => $uom) {
            if ($uom === 'Other' && trim((string) ($customUoms[$index] ?? '')) === '') {
                return true;
            }
        }

        return false;
    }

    public function appraisalPeriod()
    {
        return $this->rememberPeriod('pa:latest', fn () => Schedule::where('event_type', 'masterschedulepa')
            ->orderBy('id', 'desc')
            ->value('schedule_periode'));
    }

    public function proposed360()
    {
        return $this->checkFlowAccess('Propose 360');
    }

    public function checkFlowAccess(string $moduleTransaction): bool
    {
        $user = Auth::user();

        if (! $user) {
            return false;
        }

        $key = 'flow:'.$user->employee_id.':'.$moduleTransaction;

        if (! array_key_exists($key, self::$accessCache)) {
            self::$accessCache[$key] = $this->resolveFlowAccess($user, $moduleTransaction);
        }

        return self::$accessCache[$key];
    }

    private function resolveFlowAccess($user, string $moduleTransaction): bool
    {

        // Propose 360: assignment = karyawan yang perlu di-360 (target), bukan
        // siapa yang boleh buka menu. Akses = punya pekerjaan di modul ini.
        if ($moduleTransaction === Propose360Assignment::MODULE) {
            return Propose360Assignment::canAccess($user->employee_id, $this->appraisalPeriod());
        }

        $employee = $user->employee ?? null;

        if (!$employee) {
            return false;
        }

        $flow = Flow::forModule($moduleTransaction);

        if (!$flow) {
            return false;
        }

        $assignmentIds = json_decode($flow->assignments, true) ?? [];
        $assignments = Assignment::whereIn('id', $assignmentIds)->get();

        foreach ($assignments as $assignment) {
            $restriction = json_decode($assignment->restriction, true) ?? [];

            $pass = true;
            foreach ($restriction as $field => $allowedValues) {
                if (!in_array($employee->{$field} ?? null, $allowedValues, true)) {
                    $pass = false;
                    break;
                }
            }

            if ($pass) {
                return true; // kalau ada satu assignment yang match, lolos
            }
        }

        return false;
    }

    public function checkKpiUnit(): bool
    {
        $employeeId = Auth::user()?->employee_id;

        if (! $employeeId) {
            return false;
        }

        $key = 'kpi_unit:'.$employeeId;

        // Dulu ->with('masterCalibration')->first(): relasinya di-load tapi
        // tidak pernah dipakai, yang dibutuhkan cuma ada/tidaknya baris.
        return self::$accessCache[$key] ??= KpiUnits::where('employee_id', $employeeId)
            ->where('status_aktif', 'T')
            ->where('periode', $this->appraisalPeriod())
            ->exists();
    }

    public function appraisalActivePeriod()
    {
        $today = Carbon::today()->toDateString();

        return $this->rememberPeriod('pa:active:'.$today, fn () => Schedule::where('event_type', 'masterschedulepa')
            ->where('start_date', '<=', $today)
            ->where('end_date', '>=', $today)
            ->orderBy('id', 'desc')
            ->value('schedule_periode'));
    }

    public function getDataByName($data, $name) {
        foreach ($data as $item) {
            if ($item['name'] === $name) {
                return $item['data'];
            }
        }
        return null;
    }

    public static function notificationCacheKey(string $type, $employeeId, $filterYear): string
    {
        return 'notif:'.$type.':'.$employeeId.':'.($filterYear ?? 'current');
    }

    public static function forgetNotificationCounts($employeeId, $filterYear = null): void
    {
        foreach (['goal', 'appraisal'] as $type) {
            Cache::forget(self::notificationCacheKey($type, $employeeId, null));

            if ($filterYear) {
                Cache::forget(self::notificationCacheKey($type, $employeeId, $filterYear));
            }
        }
    }

    public function getNotificationCountsGoal($user, $filterYear)
    {
        $period = $filterYear && $this->goalPeriod() != $filterYear ? null : $this->goalPeriod();

        // Filter tahun selain periode berjalan: dulu tetap menjalankan query
        // dengan "period IS NULL" yang hasilnya selalu 0.
        if ($period === null) {
            return 0;
        }

        return Cache::remember(
            self::notificationCacheKey('goal', $user, $filterYear),
            self::NOTIFICATION_CACHE_TTL,
            fn () => $this->countGoalNotifications($user, $period)
        );
    }

    private function countGoalNotifications($user, $period): int
    {
        $category = 'Goals';

        // Dulu ->get() lalu ->count(): meng-hydrate seluruh model hanya untuk
        // menghasilkan satu angka. Sekarang dihitung di SQL.
        return ApprovalRequest::where([
            ['current_approval_id', $user],
            ['period', $period],
            ['category', $category],
            ['status', 'Pending'],
        ])
        ->whereHas('goal', function ($query) {
            $query->where('form_status', 'Submitted');
        })
        ->whereHas('employee', function ($query) {
            $query->whereNull('deleted_at');
        })
        ->count();
    }

    public function getNotificationCountsAppraisal($user, $filterYear)
    {
        $period = $filterYear && $this->appraisalPeriod() != $filterYear ? null : $this->appraisalPeriod();

        if ($period === null) {
            return 0;
        }

        return Cache::remember(
            self::notificationCacheKey('appraisal', $user, $filterYear),
            self::NOTIFICATION_CACHE_TTL,
            fn () => $this->countAppraisalNotifications($user, $period)
        );
    }

    private function countAppraisalNotifications($user, $period): int
    {

        // Kedua hitungan di bawah dulu meng-eager-load relasi lalu memfilter
        // di PHP (->get()->filter()->count()). Filternya diterjemahkan apa
        // adanya ke whereHas / whereDoesntHave, jadi hasilnya sama tapi yang
        // kembali dari database cuma angka.
        $hasCreatePaAccess = function ($query) use ($period) {
            $query->inPeriod($period)->where(function ($q) {
                $q->whereRaw('json_valid(access_menu)')
                    ->whereJsonContains('access_menu', ['createpa' => 1]);
            });
        };

        // Count for teams notifications
        // (dulu: contributors->isEmpty() && goal->isNotEmpty())
        $notifTeams = ApprovalLayerAppraisal::where('approver_id', $user)
            ->where('layer_type', 'manager')
            ->whereHas('employee', $hasCreatePaAccess)
            ->whereDoesntHave('appraisal', fn ($query) => $query->employeeDraftHiddenFrom($user, $period))
            ->whereDoesntHave('contributors', function ($query) use ($user, $period) {
                $query->where('contributor_id', $user)->where('period', $period);
            })
            ->whereHas('goal', function ($query) use ($period) {
                $query->where('period', $period);
            })
            ->count();

        // Count for 360 appraisal notifications
        // (dulu: appraisal != null && contributors->isEmpty(); sekarang 360 tidak menunggu
        // karyawan memulai PA, cukup goal periode ini ada, sama dengan tabel 360 Task)
        $notif360 = ApprovalLayerAppraisal::where('approver_id', $user)
            ->whereNotIn('layer_type', ['manager', 'calibrator'])
            ->whereHas('employee', $hasCreatePaAccess)
            ->whereHas('goal', function ($query) use ($period) {
                $query->where('period', $period);
            })
            ->whereDoesntHave('contributors', function ($query) use ($user, $period) {
                $query->where('contributor_id', $user)->where('period', $period);
            })
            ->pluck('employee_id');

        // Karyawan di luar assignment Propose 360 tidak dihitung sebagai tugas 360.
        $excluded360 = \App\Support\Propose360Assignment::excludedFrom360Ids($notif360);
        $notif360 = $notif360->reject(fn ($id) => in_array((string) $id, $excluded360, true))->count();

        return $notifTeams + $notif360;
    }

    function appraisalSummary($weightages, $formData, $employeeID, $jobLevel) {

        $calculatedFormData = [];

        $checkLayer = ApprovalLayerAppraisal::where('employee_id', $employeeID)
        ->where('layer_type', '!=', 'calibrator')
        ->selectRaw('layer_type, COUNT(*) as count')
        ->groupBy('layer_type')
        ->get();

        $layerCounts = $checkLayer->pluck('count', 'layer_type')->toArray();

        $managerCount = $layerCounts['manager'] ?? 0;
        $peersCount = $layerCounts['peers'] ?? 0;
        $subordinateCount = $layerCounts['subordinate'] ?? 0;

        $calculatedFormData = []; // Initialize result array

        // Loop through $formData first to structure results by formGroupName and contributor_type
        foreach ($formData as $data) {
            $contributorType = $data['contributor_type'];
            $formGroupName = $data['formGroupName'];
            $formDataWithCalculatedScores = []; // Array to store calculated scores for the group

            foreach ($data['formData'] as $form) {
                $formName = $form['formName'];
                $calculatedForm = ["formName" => $formName];
                if ($formName === "KPI") {
                    // Directly copy KPI achievements
                    foreach ($form as $key => $achievement) {
                        if (is_numeric($key)) {
                            $calculatedForm[$key] = $achievement;
                        }
                    }
                } else {
                    // Process other forms
                    foreach ($weightages as $item) {
                        if(in_array($jobLevel, $item['jobLevel'])){
                            foreach ($item['competencies'] as $competency) {
                                if ($competency['competency'] == $formName) {
                                    // Handle weightage360
                                    $weightage360 = 0;
    
                                    if (isset($competency['weightage360'])) {
                                        // Extract weightages for each type
                                        $weightageValues = collect($competency['weightage360'])->flatMap(function ($weightage) {
                                            return $weightage;
                                        });
    
                                        $weightage360 = $weightageValues[$contributorType] ?? 0;
    
                                        if($contributorType == 'manager'){
                                            if ($subordinateCount > 0) {
                                                $weightage360 ?? 0;
                                            }
                                            // Adjust weightages
                                            if ($subordinateCount == 0) {
                                                $weightage360 += $weightageValues['subordinate'] ?? 0;
                                            }
                                            if ($peersCount == 0) {
                                                $weightage360 += $weightageValues['peers'] ?? 0;
                                            }
                                            // if ($subordinateCount == 0 && $peersCount == 0) {
                                            //     $weightage360 += ($weightageValues['subordinate'] ?? 0) + ($weightageValues['peers'] ?? 0);
                                            // }
                                        }

                                    }
    
                                    // Calculate weighted scores
                                    foreach ($form as $key => $scores) {
                                        if (is_numeric($key)) {
                                            $calculatedForm[$key] = [];
                                            foreach ($scores as $scoreData) {
                                                $score = $scoreData['score'];
                                                // $weightedScore = ($score * ($weightage360 / 100) * ($competency['weightage'] / 100));
                                                $weightedScore = $score;
                                                $calculatedForm[$key][] = ["score" => $weightedScore];
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    }
                }

                $formDataWithCalculatedScores[] = $calculatedForm;
            }
            
            $calculatedFormData[] = [
                "formGroupName" => $formGroupName,
                "formData" => $formDataWithCalculatedScores,
                "contributor_type" => $contributorType
            ];

        }
        
        // Second part: Calculate summary averages
        $averages = [];

        // Iterate through each contributor's data
        foreach ($calculatedFormData as $contributorData) {

            $contributorType = $contributorData['contributor_type'];
            
            foreach ($contributorData['formData'] as $form) {
                $formName = $form['formName'];
                
                if ($formName === 'KPI') {
                    // Store KPI values (only from manager)
                    if ($contributorType === 'manager') {
                        foreach ($form as $key => $value) {
                            if (is_numeric($key)) {
                                // Initialize if not already set
                                if (!isset($summedScores[$formName][$key])) {
                                    $summedScores[$formName][$key] = ["achievement" => $value['achievement']];
                                }
                            }
                        }
                    }
                } else {

                    // Process forms like Culture and Leadership
                    foreach ($form as $key => $values) {

                        if (is_numeric($key)) {
                            // Initialize if not already set
                            if (!isset($summedScores[$formName][$key])) {
                                $summedScores[$formName][$key] = [];
                            }

                            // Apply weightage if peers or subordinate count is non-zero
                            foreach ($values as $index => $scoreData) {
                                // Ensure the array exists for this index
                                if (!isset($summedScores[$formName][$key][$index])) {
                                    $summedScores[$formName][$key][$index] = ["score" => 0];
                                }
                                // Accumulate the score
                                $summedScores[$formName][$key][$index]['score'] += $scoreData['score'];
                                $summedScores[$formName][$key][$index]['count'] = ($summedScores[$formName][$key][$index]['count'] ?? 0) + 1;
                                $summedScores[$formName][$key][$index]['average'] = $summedScores[$formName][$key][$index]['score'] / $summedScores[$formName][$key][$index]['count'];
                            }
                            
                        }
                        // if (is_numeric($key)) {
                        //     // Initialize if not already set
                        //     if (!isset($summedScores[$formName][$key])) {
                        //         $summedScores[$formName][$key] = [];
                        //     }

                        //     // if ($peersCount == 0 || $subordinateCount == 0) {
                        //     //     // Sum scores directly without weightage
                        //     //     $totalScore = 0;
                        //     //     $scoreCount = count($values);
                    
                        //     //     foreach ($values as $index => $scoreData) {
                        //     //         $totalScore += $scoreData['score'];
                        //     //     }
                    
                        //     //     // Calculate the average score
                        //     //     $averageScore = $scoreCount > 0 ? $totalScore / $scoreCount : 0;
                    
                        //     //     // Store the average score at this index
                        //     //     $summedScores[$formName][$key][] = ["score" => $averageScore];
                        //     // } else {
                        //         // Apply weightage if peers or subordinate count is non-zero
                        //         foreach ($values as $index => $scoreData) {
                        //             // Ensure the array exists for this index
                        //             if (!isset($summedScores[$formName][$key][$index])) {
                        //                 $summedScores[$formName][$key][$index] = ["score" => 0];
                        //             }
                        //             // Accumulate the score
                        //             $summedScores[$formName][$key][$index]['score'] += $scoreData['score'];
                        //         }
                        //     // }
                            
                        // }
                    }
                }
            }
        }

        // Format the summary response
        $summary = [
            "formGroupName" => "Appraisal Form",
            "formData" => [],
            "contributor_type" => "summary"
        ];

        // Add KPI first if exists
        if (isset($summedScores['KPI'])) {
            $kpiForm = [
                "formName" => "KPI"
            ];
            foreach ($summedScores['KPI'] as $key => $value) {
                $kpiForm[$key] = $value; // Include KPI data in the summary
            }
            $summary['formData'][] = $kpiForm; // Add KPI to the summary
        }

        // Add Culture and Leadership
        foreach (['Culture', 'Leadership', 'Technical'] as $formName) {
            if (isset($summedScores[$formName])) {
                $form = [
                    "formName" => $formName
                ];
                foreach ($summedScores[$formName] as $key => $scores) {
                    $form[$key] = $scores; // Include Culture or Leadership data in the summary
                }
                $summary['formData'][] = $form; // Add Culture or Leadership to the summary
            }
        }
        
        // Return both calculated data and summary
        return [
            'calculated_data' => $calculatedFormData,
            'summary' => $summary
        ];
    }

    function appraisalSummaryWithout360Calculation($weightages, $formData, $employeeID, $jobLevel) {

        $calculatedFormData = [];

        $checkLayer = ApprovalLayerAppraisal::where('employee_id', $employeeID)
        ->where('layer_type', '!=', 'calibrator')
        ->selectRaw('layer_type, COUNT(*) as count')
        ->groupBy('layer_type')
        ->get();

        $layerCounts = $checkLayer->pluck('count', 'layer_type')->toArray();

        $managerCount = $layerCounts['manager'] ?? 0;
        $peersCount = $layerCounts['peers'] ?? 0;
        $subordinateCount = $layerCounts['subordinate'] ?? 0;

        $calculatedFormData = []; // Initialize result array

        // Loop through $formData first to structure results by formGroupName and contributor_type
        foreach ($formData as $data) {
            $contributorType = $data['contributor_type'];
            $formGroupName = $data['formGroupName'];
            $formDataWithCalculatedScores = []; // Array to store calculated scores for the group

            foreach ($data['formData'] as $form) {
                $formName = $form['formName'];
                $calculatedForm = ["formName" => $formName];
                if ($formName === "KPI") {
                    // Directly copy KPI achievements
                    foreach ($form as $key => $achievement) {
                        if (is_numeric($key)) {
                            $calculatedForm[$key] = $achievement;
                        }
                    }
                } else {
                    // Process other forms
                    foreach ($weightages as $item) {
                        if(in_array($jobLevel, $item['jobLevel'])){
                            foreach ($item['competencies'] as $competency) {
                                if ($competency['competency'] == $formName) {
                                    // Handle weightage360
                                    $weightage360 = 0;
    
                                    if (isset($competency['weightage360'])) {
                                        // Extract weightages for each type
                                        $weightageValues = collect($competency['weightage360'])->flatMap(function ($weightage) {
                                            return $weightage;
                                        });
    
                                        $weightage360 = $weightageValues[$contributorType] ?? 0;
    
                                        if($contributorType == 'manager'){
                                            if ($subordinateCount > 0) {
                                                $weightage360 ?? 0;
                                            }
                                            // Adjust weightages
                                            if ($subordinateCount == 0) {
                                                $weightage360 += $weightageValues['subordinate'] ?? 0;
                                            }
                                            if ($peersCount == 0) {
                                                $weightage360 += $weightageValues['peers'] ?? 0;
                                            }
                                            // if ($subordinateCount == 0 && $peersCount == 0) {
                                            //     $weightage360 += ($weightageValues['subordinate'] ?? 0) + ($weightageValues['peers'] ?? 0);
                                            // }
                                        }

                                    }
    
                                    // Calculate weighted scores
                                    foreach ($form as $key => $scores) {
                                        if (is_numeric($key)) {
                                            $calculatedForm[$key] = [];
                                            foreach ($scores as $scoreData) {
                                                $score = $scoreData['score'];
                                                $weightedScore = $score;
                                                $calculatedForm[$key][] = ["score" => $weightedScore];
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    }
                }

                $formDataWithCalculatedScores[] = $calculatedForm;
            }
            
            $calculatedFormData[] = [
                "formGroupName" => $formGroupName,
                "formData" => $formDataWithCalculatedScores,
                "contributor_type" => $contributorType
            ];

        }
        
        // Second part: Calculate summary averages
        $averages = [];

        // Iterate through each contributor's data
        foreach ($calculatedFormData as $contributorData) {

            $contributorType = $contributorData['contributor_type'];
            
            foreach ($contributorData['formData'] as $form) {
                $formName = $form['formName'];
                
                if ($formName === 'KPI') {
                    // Store KPI values (only from manager)
                    if ($contributorType === 'manager') {
                        foreach ($form as $key => $value) {
                            if (is_numeric($key)) {
                                // Initialize if not already set
                                if (!isset($summedScores[$formName][$key])) {
                                    $summedScores[$formName][$key] = ["achievement" => $value['achievement']];
                                }
                            }
                        }
                    }
                } else {

                    // Process forms like Culture and Leadership
                    foreach ($form as $key => $values) {

                        if (is_numeric($key)) {
                            // Initialize if not already set
                            if (!isset($summedScores[$formName][$key])) {
                                $summedScores[$formName][$key] = [];
                            }

                            // Apply weightage if peers or subordinate count is non-zero
                            foreach ($values as $index => $scoreData) {
                                // Ensure the array exists for this index
                                if (!isset($summedScores[$formName][$key][$index])) {
                                    $summedScores[$formName][$key][$index] = ["score" => 0];
                                }
                                // Accumulate the score
                                $summedScores[$formName][$key][$index]['score'] += $scoreData['score'];
                            }
                            
                        }
                        // if (is_numeric($key)) {
                        //     // Initialize if not already set
                        //     if (!isset($summedScores[$formName][$key])) {
                        //         $summedScores[$formName][$key] = [];
                        //     }

                        //     // if ($peersCount == 0 || $subordinateCount == 0) {
                        //     //     // Sum scores directly without weightage
                        //     //     $totalScore = 0;
                        //     //     $scoreCount = count($values);
                    
                        //     //     foreach ($values as $index => $scoreData) {
                        //     //         $totalScore += $scoreData['score'];
                        //     //     }
                    
                        //     //     // Calculate the average score
                        //     //     $averageScore = $scoreCount > 0 ? $totalScore / $scoreCount : 0;
                    
                        //     //     // Store the average score at this index
                        //     //     $summedScores[$formName][$key][] = ["score" => $averageScore];
                        //     // } else {
                        //         // Apply weightage if peers or subordinate count is non-zero
                        //         foreach ($values as $index => $scoreData) {
                        //             // Ensure the array exists for this index
                        //             if (!isset($summedScores[$formName][$key][$index])) {
                        //                 $summedScores[$formName][$key][$index] = ["score" => 0];
                        //             }
                        //             // Accumulate the score
                        //             $summedScores[$formName][$key][$index]['score'] += $scoreData['score'];
                        //         }
                        //     // }
                            
                        // }
                    }
                }
            }
        }

        // Format the summary response
        $summary = [
            "formGroupName" => "Appraisal Form",
            "formData" => [],
            "contributor_type" => "summary"
        ];

        // Add KPI first if exists
        if (isset($summedScores['KPI'])) {
            $kpiForm = [
                "formName" => "KPI"
            ];
            foreach ($summedScores['KPI'] as $key => $value) {
                $kpiForm[$key] = $value; // Include KPI data in the summary
            }
            $summary['formData'][] = $kpiForm; // Add KPI to the summary
        }

        // Add Culture and Leadership
        foreach (['Culture', 'Leadership', 'Technical'] as $formName) {
            if (isset($summedScores[$formName])) {
                $form = [
                    "formName" => $formName
                ];
                foreach ($summedScores[$formName] as $key => $scores) {
                    $form[$key] = $scores; // Include Culture or Leadership data in the summary
                }
                $summary['formData'][] = $form; // Add Culture or Leadership to the summary
            }
        }
        
        // Return both calculated data and summary
        return [
            'calculated_data' => $calculatedFormData,
            'summary' => $summary
        ];
    }

    function normalizeTarget($value): ?float
    {
        if ($value === null || trim((string)$value) === '') {
            return null;
        }

        $value = trim((string)$value);

        $hasDot = str_contains($value, '.');
        $hasComma = str_contains($value, ',');

        // hanya titik
        if ($hasDot && !$hasComma) {

            $parts = explode('.', $value);

            // 1.000.000
            if (
                count($parts) > 2
                ||
                (
                    count($parts) === 2
                    && strlen($parts[0]) > 1
                    && strlen($parts[1]) === 3
                )
            ) {

                $value = str_replace('.', '', $value);

            } else {
                // decimal: 5.000
                $value = str_replace(',', '', $value);
            }

        }
        // hanya koma
        elseif ($hasComma && !$hasDot) {

            $parts = explode(',', $value);

            // 10,000,000
            if (
                count($parts) > 1 &&
                collect(array_slice($parts, 1))
                    ->every(fn($x)=>strlen($x)==3)
            ) {

                $value = str_replace(',', '', $value);

            } else {

                // decimal EU
                $value = str_replace(',', '.', $value);
            }

        }
        // campur
        elseif ($hasDot && $hasComma) {

            $lastDot = strrpos($value,'.');
            $lastComma = strrpos($value,',');

            if ($lastComma > $lastDot) {

                // 1.000,50
                $value = str_replace('.', '', $value);
                $value = str_replace(',', '.', $value);

            } else {

                // 1,000.50
                $value = str_replace(',', '', $value);
            }
        }

        return (float)$value;
    }

}
