<?php

namespace App\Support;

use App\Models\EmployeeAppraisal;
use App\Models\Schedule;
use App\Services\AppService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * Satu-satunya aturan "penilaian (PA) sedang dibuka untuk karyawan ini":
 * ada Schedule PA yang belum dihapus, sedang berjalan hari ini, untuk periode
 * appraisal berjalan, dan karyawannya masuk cakupan schedule tersebut.
 *
 * Dibaca langsung dari schedules, bukan dari flag access_menu.createpa yang
 * cuma salinan dan bisa tertinggal (schedule dihapus / belum mulai).
 */
class PaScheduleAccess
{
    /** Schedule PA yang sedang berjalan hari ini, semua periode. */
    private static function runningSchedules(): Collection
    {
        $today = Carbon::today()->toDateString();

        return Schedule::where('event_type', 'schedulepa')
            ->where('start_date', '<=', $today)
            ->where('end_date', '>=', $today)
            ->get();
    }

    /** Batasi query employees / employees_pa ke cakupan satu schedule. */
    public static function constrainToSchedule($query, $schedule)
    {
        $filters = [
            'work_area_code' => $schedule->location_filter,
            'contribution_level_code' => $schedule->company_filter,
            'group_company' => $schedule->bisnis_unit,
            'employee_type' => $schedule->employee_type,
        ];

        foreach ($filters as $column => $values) {
            if ($values) {
                $query->whereIn($column, explode(',', $values));
            }
        }

        if (! empty($schedule->start_join_date)) {
            $query->where('date_of_joining', '>=', $schedule->start_join_date);
        }

        if (! empty($schedule->last_join_date)) {
            $query->where('date_of_joining', '<=', $schedule->last_join_date);
        }

        return $query;
    }

    /** Batasi query EmployeeAppraisal ke karyawan yang PA-nya sedang dibuka. */
    public static function constrainToOpen(Builder $query): Builder
    {
        $period = app(AppService::class)->appraisalPeriod();

        return self::constrainToAny(
            $query,
            self::runningSchedules()->filter(fn ($s) => $period && $s->schedule_periode == $period)
        );
    }

    private static function constrainToAny(Builder $query, Collection $schedules): Builder
    {
        if ($schedules->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function ($q) use ($schedules) {
            foreach ($schedules as $schedule) {
                $q->orWhere(fn ($w) => self::constrainToSchedule($w, $schedule));
            }
        });
    }

    /** Boleh membuat / mengubah penilaian karyawan ini sekarang? */
    public static function isOpen(?string $employeeId): bool
    {
        return in_array((string) $employeeId, self::openIds([$employeeId]), true);
    }

    /**
     * employee_id dari $employeeIds yang PA-nya sedang dibuka.
     *
     * @return array<int, string>
     */
    public static function openIds(iterable $employeeIds): array
    {
        $ids = collect($employeeIds)->filter()->unique()->values();
        $period = app(AppService::class)->appraisalPeriod();

        if (! $period || $ids->isEmpty()) {
            return [];
        }

        return EmployeeAppraisal::inPeriod($period)
            ->tap(fn ($q) => self::constrainToOpen($q))
            ->whereIn('employee_id', $ids)
            ->pluck('employee_id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    /**
     * Admin on behalf tidak dibatasi schedule, tapi tetap dibatasi untuk
     * penilaian dirinya sendiri.
     */
    public static function adminMayBypass(?string $employeeId): bool
    {
        $user = Auth::user();

        return $user
            && (string) $user->employee_id !== (string) $employeeId
            && $user->can('viewonbehalf')
            && $user->can('approvalonbehalf');
    }

    public static function closedMessage(): string
    {
        return 'Appraisal schedule is not open for this employee.';
    }

    /**
     * employee_id (sebagai key) yang masih dicakup Schedule PA lain yang sedang
     * berjalan. Dipakai saat menulis flag access_menu supaya menutup satu
     * schedule tidak ikut menutup karyawan yang dicakup schedule lain.
     */
    public static function coveredEmployeeIds(): Collection
    {
        return self::constrainToAny(EmployeeAppraisal::query(), self::runningSchedules())
            ->pluck('employee_id')
            ->flip();
    }
}
