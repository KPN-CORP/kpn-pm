<?php

namespace App\Services;

use App\Models\Appraisal;
use App\Models\AppraisalContributor;
use App\Models\EmployeeAppraisal;
use App\Models\Goal;
use App\Support\GoalOptions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Sumber data report Achievement (Admin > Report): layar, popup dan Excel.
 *
 * Satu baris per karyawan, termasuk yang belum mengisi achievement dan yang
 * belum punya goal. Achievement dari menu Achievement (kpi_achievements) dan
 * dari form PA (appraisals.form_data) tidak digabung: angka PA selalu
 * ditampilkan terpisah.
 */
class AchievementReportService
{
    public const VIA_PA = 'via_pa';

    public const NOT_FILLED = 'not_filled';

    public const NO_GOAL = 'no_goal';

    public function __construct(private AppService $appService) {}

    /**
     * @param  array  $filters  group_company / location / company dari form filter
     * @param  array  $restriction  batasan role: group_company / work_area_code / contribution_level_code
     */
    public function query(int $period, array $filters = [], array $restriction = []): Builder
    {
        $start = "$period-01-01";
        $end = "$period-12-31";

        $query = EmployeeAppraisal::withTrashed()
            ->notPaTerminated()
            ->whereNotExists(fn ($s) => $s->selectRaw('1')->from('employee_pa_period_exclusions as pa_excl')
                ->whereColumn('pa_excl.employee_id', 'employees_pa.employee_id')
                ->where('pa_excl.period', $period))
            ->leftJoin('goals as g', fn ($j) => $j->on('g.employee_id', '=', 'employees_pa.employee_id')
                ->where('g.period', $period)
                ->whereNull('g.deleted_at'))
            // Ikut periode ini: sudah masuk dan belum resign sebelum tahun
            // periode, atau punya goal/appraisal di periode ini.
            ->where(fn ($w) => $w
                ->where(fn ($q) => $q
                    ->where(fn ($d) => $d->whereNull('employees_pa.deleted_at')->orWhere('employees_pa.deleted_at', '>=', $start))
                    ->where(fn ($d) => $d->whereNull('employees_pa.date_of_joining')->orWhere('employees_pa.date_of_joining', '<=', $end)))
                ->orWhereNotNull('g.id')
                ->orWhereExists(fn ($s) => $s->selectRaw('1')->from('appraisals as ax')
                    ->whereColumn('ax.employee_id', 'employees_pa.employee_id')
                    ->where('ax.period', $period)
                    ->whereNull('ax.deleted_at')));

        // Batasan role dan filter layar sama-sama AND, sama seperti Download.
        $criteria = [
            ['group_company', $restriction['group_company'] ?? []],
            ['contribution_level_code', $restriction['contribution_level_code'] ?? []],
            ['work_area_code', $restriction['work_area_code'] ?? []],
            ['group_company', $filters['group_company'] ?? []],
            ['contribution_level_code', $filters['company'] ?? []],
            ['work_area_code', $filters['location'] ?? []],
        ];

        foreach ($criteria as [$column, $values]) {
            $values = array_filter((array) $values, fn ($v) => $v !== null && $v !== '');

            if ($values) {
                $query->whereIn("employees_pa.$column", $values);
            }
        }

        return $query;
    }

    /**
     * Tambahkan achievement (k), appraisal yang sudah di-submit (a) dan review
     * manager yang sudah Approved (c). Maksimal satu baris per goal.
     */
    public function withSources(Builder $query): Builder
    {
        return $query
            ->leftJoin('kpi_achievements as k', fn ($j) => $j->whereRaw('k.id = (SELECT MIN(k2.id) FROM kpi_achievements k2
                WHERE k2.goal_id = g.id AND k2.deleted_at IS NULL)'))
            ->leftJoin('appraisals as a', fn ($j) => $j->whereRaw("a.id = (SELECT a2.id FROM appraisals a2
                WHERE a2.goals_id = g.id AND a2.deleted_at IS NULL AND a2.form_status IN ('Submitted', 'Approved')
                ORDER BY a2.created_at DESC, a2.id LIMIT 1)"))
            ->leftJoin('appraisal_contributors as c', fn ($j) => $j->whereRaw("c.id = (SELECT MAX(c2.id) FROM appraisal_contributors c2
                WHERE c2.appraisal_id = a.id AND c2.contributor_type = 'manager' AND c2.status = 'Approved' AND c2.deleted_at IS NULL)"))
            ->select([
                'employees_pa.employee_id', 'employees_pa.fullname', 'employees_pa.deleted_at',
                'g.id as goal_id',
                'k.id as achievement_id', 'k.approval_status', 'k.current_approver_employee_id',
                'k.created_at as ach_created_at', 'k.updated_at as ach_updated_at',
                'a.id as appraisal_id', 'a.created_at as pa_created_at', 'a.updated_at as pa_updated_at',
                'c.id as contributor_id',
            ]);
    }

    /**
     * Status baris dalam SQL, untuk filter/sort/search. Harus sama dengan hydrate().
     */
    public function statusSql(): string
    {
        $pa = '('.$this->filledSql('a.form_data').' OR '.$this->filledSql('c.form_data').')';

        return "(CASE WHEN g.id IS NULL THEN '".self::NO_GOAL."'
            WHEN k.id IS NOT NULL THEN k.approval_status
            WHEN a.id IS NOT NULL AND $pa THEN '".self::VIA_PA."'
            ELSE '".self::NOT_FILLED."' END)";
    }

    /**
     * Versi SQL dari paKpis() !== null. Form PA sejak 2026 punya tracking
     * bulanan ('ach'); yang lama hanya satu nilai 'achievement'.
     */
    private function filledSql(string $column): string
    {
        return "COALESCE(IF(JSON_CONTAINS_PATH($column, 'one', '$.formData[*].*.ach'),
            CAST(JSON_EXTRACT($column, '$.formData[*].*.ach.*') AS CHAR) REGEXP '[0-9]',
            CAST(JSON_EXTRACT($column, '$.formData[*].*.achievement') AS CHAR) REGEXP '[0-9]'), 0)";
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::VIA_PA => __('Filled in PA Only'),
            self::NOT_FILLED => __('Achievement Not Filled'),
            self::NO_GOAL => __('No Goal Yet'),
            default => $status,
        };
    }

    /** Penjelasan status, tampil sebagai tooltip di tombol filter dan badge. */
    public static function statusHint(string $status): string
    {
        return match ($status) {
            self::VIA_PA => __('Achievement is filled in the PA form, but not in the Achievement menu.'),
            self::NOT_FILLED => __('Has a goal, but achievement is not filled in the Achievement menu or the PA form.'),
            self::NO_GOAL => __('Has no goal in this period, so achievement cannot be filled yet.'),
            default => '',
        };
    }

    /**
     * Lengkapi baris hasil withSources() dengan goal, achievement dan angka PA.
     * Semua diambil per kumpulan baris, bukan per baris.
     */
    public function hydrate(Collection $rows): Collection
    {
        $goals = Goal::whereIn('id', $rows->pluck('goal_id')->filter())->get()->keyBy('id');
        $achievements = KPIAchievementService::getByGoals($rows->pluck('achievement_id', 'goal_id')->filter()->keys());
        $appraisals = Appraisal::whereIn('id', $rows->pluck('appraisal_id')->filter())->get(['id', 'form_data'])->keyBy('id');
        $reviews = AppraisalContributor::whereIn('id', $rows->pluck('contributor_id')->filter())->get(['id', 'form_data'])->keyBy('id');

        foreach ($rows as $row) {
            $goal = $goals->get($row->goal_id);
            $row->goalModel = $goal;
            $row->achievements = $achievements[$row->goal_id] ?? [];
            $row->pa = $goal && $row->appraisal_id
                ? $this->paAchievement($goal, $appraisals->get($row->appraisal_id)?->form_data, $reviews->get($row->contributor_id)?->form_data)
                : null;
            $row->paDiffers = $row->pa && $row->achievements && $this->differs($row->pa['kpis'], $row->achievements);
            $row->status = match (true) {
                ! $goal => self::NO_GOAL,
                (bool) $row->achievement_id => $row->approval_status,
                (bool) $row->pa => self::VIA_PA,
                default => self::NOT_FILLED,
            };
        }

        return $rows;
    }

    /**
     * Achievement dari PA: angka manager kalau review-nya sudah Approved,
     * selain itu angka karyawan. Null kalau di PA belum ada yang terisi.
     *
     * @return array{source: string, kpis: array}|null
     */
    private function paAchievement(Goal $goal, $selfForm, $managerForm): ?array
    {
        foreach (['Manager' => $managerForm, 'Employee' => $selfForm] as $source => $form) {
            $kpis = $this->paKpis($goal, $form);

            if ($kpis !== null) {
                return ['source' => $source, 'kpis' => $kpis];
            }
        }

        return null;
    }

    private function paKpis(Goal $goal, $form): ?array
    {
        $forms = (is_array($form) ? $form : json_decode($form ?? '', true))['formData'] ?? [];
        $saved = collect($forms)->first(fn ($f) => ($f['formName'] ?? null) === 'KPI') ?? [];
        $items = collect($saved)->filter(fn ($item) => is_array($item));
        $hasNumber = fn ($value) => preg_match('/[0-9]/', (string) $value) === 1;

        $filled = $items->contains(fn ($item) => isset($item['ach']))
            ? $items->contains(fn ($item) => collect($item['ach'] ?? [])->contains($hasNumber))
            : $items->contains(fn ($item) => $hasNumber($item['achievement'] ?? null));

        if (! $filled) {
            return null;
        }

        $kpis = [];
        $files = KPIService::achievementFiles($goal, $forms);

        foreach (json_decode($goal->form_data, true) ?? [] as $index => $kpi) {
            $item = $saved[$index] ?? [];
            // Angka yang tersimpan saat submit, yaitu yang dipakai untuk skor PA.
            $actual = $item['achievement'] ?? null;
            $hasActual = $hasNumber($actual);

            $kpi['ach'] = array_replace(array_fill(1, 12, null), $item['ach'] ?? []);
            $kpi['attachment'] = $files[$index] ?? [];
            $kpi['actual'] = $hasActual ? $actual : null;
            $kpi['achievement'] = $hasActual && ! empty($kpi['type'])
                ? round($this->appService->evaluate($actual, $kpi['target'] ?? 0, $kpi['type']), 2)
                : null;
            $kpi['review_period_label'] = GoalOptions::reviewPeriodLabels()[$kpi['review_period'] ?? ''] ?? '-';
            $kpi['calculation_method_label'] = GoalOptions::calculationMethodLabels()[KPIService::normalizeCalcMethod($kpi['calculation_method'] ?? null) ?? ''] ?? '-';

            $kpis[$index] = $kpi;
        }

        return $kpis;
    }

    /** Ada bulan yang nilainya di PA berbeda dari menu Achievement. */
    private function differs(array $paKpis, array $achievements): bool
    {
        $number = fn ($v) => $v === null || $v === '' ? null : round((float) str_replace(',', '', (string) $v), 2);

        foreach ($paKpis as $kpi) {
            $months = $achievements[$kpi['kpi_id'] ?? '']['ach'] ?? [];

            foreach ($kpi['ach'] as $month => $value) {
                if ($number($value) !== $number($months[$month] ?? null)) {
                    return true;
                }
            }
        }

        return false;
    }
}
