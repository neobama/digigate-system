<?php

namespace App\Services;

use App\Enums\AttendanceType;
use App\Models\Attendance;
use App\Models\Employee;
use App\Models\LeaveRequest;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class AttendanceWorkingHoursService
{
    public function timezone(): string
    {
        return (string) config('app.timezone', 'Asia/Jakarta');
    }

    /**
     * @param  array<int, string>  $statuses
     */
    public function findForDay(
        Employee $employee,
        Carbon $date,
        AttendanceType $type,
        array $statuses = ['pending', 'approved']
    ): ?Attendance {
        [$start, $end] = $this->dayRange($date);

        return Attendance::query()
            ->where('employee_id', $employee->id)
            ->where('type', $type)
            ->whereBetween('recorded_at', [$start, $end])
            ->whereIn('status', $statuses)
            ->orderBy('recorded_at')
            ->first();
    }

    public function hasSubmittedToday(Employee $employee, AttendanceType $type): bool
    {
        return $this->findForDay($employee, now($this->timezone()), $type) !== null;
    }

    public function canTapOutToday(Employee $employee): bool
    {
        return $this->findForDay($employee, now($this->timezone()), AttendanceType::TapIn) !== null;
    }

    public function resolveNextType(Employee $employee): ?AttendanceType
    {
        return $this->dailySummary($employee, now($this->timezone()))['next_type'];
    }

    public function calculateMinutes(?Attendance $tapIn, ?Attendance $tapOut, bool $approvedOnly = true): ?int
    {
        if (! $tapIn || ! $tapOut) {
            return null;
        }

        if ($approvedOnly && ($tapIn->status !== 'approved' || $tapOut->status !== 'approved')) {
            return null;
        }

        if ($tapOut->recorded_at->lessThanOrEqualTo($tapIn->recorded_at)) {
            return null;
        }

        return (int) $tapIn->recorded_at->diffInMinutes($tapOut->recorded_at);
    }

    /** Load only the taps needed for the requested date and employees on this page. */
    public function employeesForDate(Carbon $date): Builder
    {
        return Employee::query()
            ->where('is_active', true)
            ->with(['attendances' => fn ($relation) => $this->dayTaps($relation->getQuery(), $date)]);
    }

    private function dayTaps(Builder $query, Carbon $date): Builder
    {
        return $query
            ->select(['id', 'employee_id', 'type', 'recorded_at', 'status', 'is_within_radius', 'change_request_note', 'proposed_recorded_at'])
            ->whereBetween('recorded_at', $this->dayRange($date))
            ->whereIn('status', ['pending', 'approved'])
            ->orderBy('recorded_at')
            ->orderBy('id');
    }

    /** @param  Collection<int, Attendance>|null  $dayTaps  Ordered taps from employeesForDate(). */
    public function dailySummary(Employee $employee, Carbon $date, ?Collection $dayTaps = null): array
    {
        $dayTaps ??= $this->dayTaps($employee->attendances()->getQuery(), $date)->get();
        $tapIn = $dayTaps->firstWhere('type', AttendanceType::TapIn);
        $tapOut = $dayTaps->firstWhere('type', AttendanceType::TapOut);
        $minutes = $this->calculateMinutes($tapIn, $tapOut);

        return [
            'employee' => $employee,
            'date' => $date->copy()->startOfDay(),
            'tap_in' => $tapIn,
            'tap_out' => $tapOut,
            'next_type' => ! $tapIn ? AttendanceType::TapIn : (! $tapOut ? AttendanceType::TapOut : null),
            'working_minutes' => $minutes,
            'working_hours_label' => self::formatMinutes($minutes),
            'is_complete' => $tapIn !== null && $tapOut !== null,
            'is_verified' => $minutes !== null,
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function summariesForDate(Carbon $date, ?string $employeeId = null): Collection
    {
        $query = $this->employeesForDate($date)
            ->select(['id', 'name'])
            ->orderBy('name');

        if ($employeeId) {
            $query->where('id', $employeeId);
        }

        return $query
            ->get()
            ->map(fn (Employee $employee) => $this->dailySummary($employee, $date, $employee->attendances));
    }

    public static function formatMinutes(?int $minutes): string
    {
        if ($minutes === null) {
            return '-';
        }

        $hours = intdiv($minutes, 60);
        $remainingMinutes = $minutes % 60;

        if ($hours > 0 && $remainingMinutes > 0) {
            return "{$hours} jam {$remainingMinutes} menit";
        }

        if ($hours > 0) {
            return "{$hours} jam";
        }

        return "{$remainingMinutes} menit";
    }

    public static function formatAttendanceTime(?Attendance $attendance): string
    {
        if (! $attendance) {
            return '-';
        }

        $time = $attendance->recorded_at->format('H:i');

        if ($attendance->hasPendingChangeRequest()) {
            return $time.' (koreksi menunggu)';
        }

        $statusSuffix = match ($attendance->status) {
            'pending' => ' (menunggu)',
            'rejected' => ' (ditolak)',
            default => '',
        };

        return $time.$statusSuffix;
    }

    /**
     * Hari hadir = tanggal unik tap-in approved + hari izin/sakit/cuti yang disetujui.
     */
    public function countPresentDays(Employee $employee, int $month, int $year): int
    {
        $tz = $this->timezone();
        $start = Carbon::create($year, $month, 1, 0, 0, 0, $tz)->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $tapDates = Attendance::query()
            ->where('employee_id', $employee->id)
            ->where('type', AttendanceType::TapIn)
            ->where('status', 'approved')
            ->whereBetween('recorded_at', [$start, $end])
            ->pluck('recorded_at')
            ->map(fn ($at) => Carbon::parse($at)->timezone($tz)->toDateString());

        $leaveDates = LeaveRequest::query()
            ->where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $end->toDateString())
            ->whereDate('end_date', '>=', $start->toDateString())
            ->get()
            ->flatMap(fn (LeaveRequest $leave) => $leave->datesInMonth($month, $year));

        return $tapDates
            ->merge($leaveDates)
            ->unique()
            ->count();
    }

    /**
     * @return array{
     *     min_days: int,
     *     days_present: int,
     *     missing_days: int,
     *     daily_rate: float,
     *     deduction: float
     * }
     */
    public function attendanceDeductionFor(Employee $employee, int $month, int $year): array
    {
        $minDays = max(1, (int) config('attendance.min_present_days', 24));
        $daysPresent = $this->countPresentDays($employee, $month, $year);
        $missingDays = max(0, $minDays - $daysPresent);
        $baseSalary = (float) $employee->base_salary;
        $dailyRate = $baseSalary / $minDays;
        $deduction = round($dailyRate * $missingDays, 2);

        return [
            'min_days' => $minDays,
            'days_present' => $daysPresent,
            'missing_days' => $missingDays,
            'daily_rate' => round($dailyRate, 2),
            'deduction' => $deduction,
        ];
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function dayRange(Carbon $date): array
    {
        $localized = $date->copy()->timezone($this->timezone());

        return [
            $localized->copy()->startOfDay(),
            $localized->copy()->endOfDay(),
        ];
    }
}
