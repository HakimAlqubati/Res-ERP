<?php

namespace App\Modules\HR\AttendanceReports\Calculators;

use App\Enums\HR\Attendance\AttendanceReportStatus;
use App\Models\Employee;
use App\Models\EmployeePeriodHistory;
use App\Models\EmployeeServiceTermination;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Class TotalSupposedHoursCalculator
 * 
 * A specialized, high-performance calculator dedicated exclusively to computing 
 * the total supposed work hours (totalSupposed) for an employee within a given date range.
 * It bypasses heavy report generation and returns only the final computed value.
 */
class TotalSupposedHoursCalculator
{
    /**
     * Internal calculation logic returning raw stats.
     */
    protected function getCalculationStats(Employee $employee, Carbon|string $startDate, Carbon|string $endDate): array
    {
        $start = $startDate instanceof Carbon ? $startDate->copy() : Carbon::parse($startDate);
        $end   = $endDate instanceof Carbon ? $endDate->copy() : Carbon::parse($endDate);
        
        $startDateStr = $start->toDateString();
        $endDateStr   = $end->toDateString();

        $histories = EmployeePeriodHistory::with('workPeriod')
            ->active()
            ->where('employee_id', $employee->id)
            ->where('start_date', '<=', $endDateStr)
            ->where(function ($query) use ($startDateStr) {
                $query->whereNull('end_date')
                      ->orWhere('end_date', '>=', $startDateStr);
            })
            ->get();

        $leaves = DB::table('hr_employee_applications')
            ->join('hr_leave_requests', 'hr_employee_applications.id', '=', 'hr_leave_requests.application_id')
            ->where('hr_employee_applications.application_type_id', 1)
            ->where('hr_employee_applications.status', 'approved')
            ->where('hr_employee_applications.employee_id', $employee->id)
            ->where(function ($q) use ($startDateStr, $endDateStr) {
                $q->where('hr_leave_requests.start_date', '<=', $endDateStr)
                  ->where('hr_leave_requests.end_date', '>=', $startDateStr);
            })
            ->select('hr_leave_requests.start_date as from_date', 'hr_leave_requests.end_date as to_date')
            ->get();

        $termination = DB::table('hr_employee_service_terminations')
            ->where('employee_id', $employee->id)
            ->where('status', EmployeeServiceTermination::STATUS_APPROVED)
            ->join('hr_employees', 'hr_employees.id', '=', 'hr_employee_service_terminations.employee_id')
            ->where('hr_employees.active', 0)
            ->select('termination_date')
            ->first();

        $termDate = $termination ? $termination->termination_date : null;

        $totalSecondsAllDays = 0;
        $workedDaysCount = 0;
        $dailyEntries = [];

        $date = $start->copy();

        while ($date->lte($end)) {
            $currentDay = strtolower($date->format('D'));
            $dateString = $date->toDateString();

            if ($termDate && Carbon::parse($termDate)->lt($date)) {
                $dailyEntries[] = [
                    'day_status' => AttendanceReportStatus::Terminated->value,
                    'daily_supposed_seconds' => 0,
                ];
                $date->addDay();
                continue;
            }

            $onLeave = $leaves->first(function ($l) use ($date) {
                return $date->between($l->from_date, $l->to_date);
            });

            if ($onLeave) {
                $dailyEntries[] = [
                    'day_status' => AttendanceReportStatus::Leave->value,
                    'daily_supposed_seconds' => 0,
                ];
                $date->addDay();
                continue;
            }

            $matchingPeriods = $histories->filter(function ($history) use ($dateString, $currentDay) {
                $dayMatch = $this->getDayOfWeekValue($history->day_of_week) === $currentDay;
                $startOk  = is_null($history->start_date) || $history->start_date <= $dateString;
                $endOk    = is_null($history->end_date) || $history->end_date >= $dateString;
                return $dayMatch && $startOk && $endOk;
            });

            $dailySeconds = 0;
            foreach ($matchingPeriods as $history) {
                $startRaw = $history->start_time ?? $history?->workPeriod?->start_at;
                $endRaw   = $history->end_time ?? $history?->workPeriod?->end_at;
                
                if (!$startRaw || !$endRaw) continue;

                try {
                    $startCarbon = Carbon::createFromFormat('H:i:s', Carbon::parse($startRaw)->format('H:i:s'));
                    $endCarbon   = Carbon::createFromFormat('H:i:s', Carbon::parse($endRaw)->format('H:i:s'));

                    if ($history?->workPeriod?->day_and_night == 1 || $endCarbon->lte($startCarbon)) {
                        $endCarbon->addDay();
                    }

                    $dailySeconds += $startCarbon->diffInSeconds($endCarbon);
                } catch (\Exception $e) {
                    continue; 
                }
            }

            if ($dailySeconds > 0) {
                $totalSecondsAllDays += $dailySeconds;
                $workedDaysCount++;
            }

            $dailyEntries[] = [
                'day_status' => $dailySeconds > 0
                    ? AttendanceReportStatus::Present->value
                    : AttendanceReportStatus::NoPeriods->value,
                'daily_supposed_seconds' => $dailySeconds,
            ];

            $date->addDay();
        }

        $isFullMonth = $start->day === 1
            && $end->day === $end->daysInMonth
            && $start->month === $end->month
            && $start->year === $end->year;

        $adjustedSeconds = $totalSecondsAllDays;
        $adjustedDays = $workedDaysCount;

        if ($isFullMonth && $employee->has_auto_weekly_leave) {
            $deduction = self::calculateAutoWeeklyLeaveDeduction(
                $dailyEntries,
                $employee->max_weekly_leave_days
            );

            $adjustedSeconds = max(0, $totalSecondsAllDays - $deduction['seconds']);
            $adjustedDays = max(0, $workedDaysCount - $deduction['days']);
        }

        return [
            'adjusted_seconds' => $adjustedSeconds,
            'adjusted_days'    => $adjustedDays,
        ];
    }

    /**
     * Calculate auto weekly leave supposed-hours deduction across effective days.
     *
     * Excludes non-working days (no_periods, terminated), chunks the remaining
     * effective days (scheduled + leave) into full 7-day weeks, and deducts the
     * last scheduled day's supposed seconds per week up to the optional cap.
     *
     * @param iterable<array{day_status?: string, daily_supposed_seconds?: int}> $days
     * @param int|null $maxLeaveDays
     * @return array{seconds: int, days: int}
     */
    public static function calculateAutoWeeklyLeaveDeduction(iterable $days, ?int $maxLeaveDays = null): array
    {
        $excludedStatuses = [
            AttendanceReportStatus::NoPeriods->value,
            AttendanceReportStatus::Terminated->value,
        ];

        $effectiveDays = collect($days)
            ->filter(fn ($day) => is_array($day)
                && isset($day['day_status'])
                && !in_array($day['day_status'], $excludedStatuses, true))
            ->values();

        $deductionSeconds = 0;
        $deductionDays = 0;

        foreach ($effectiveDays->chunk(7) as $week) {
            if ($week->count() < 7) {
                continue;
            }

            if ($maxLeaveDays !== null && $deductionDays >= $maxLeaveDays) {
                break;
            }

            $lastScheduled = $week->last(fn ($day) => (int) ($day['daily_supposed_seconds'] ?? 0) > 0);
            if ($lastScheduled !== null) {
                $deductionSeconds += (int) $lastScheduled['daily_supposed_seconds'];
                $deductionDays++;
            }
        }

        return [
            'seconds' => $deductionSeconds,
            'days'    => $deductionDays,
        ];
    }

    /**
     * Calculate the total supposed hours efficiently.
     *
     * @param Employee $employee The target employee.
     * @param Carbon|string $startDate The start date.
     * @param Carbon|string $endDate The end date.
     * @param bool $returnFormatted If true, returns formatted string like "180 h 30 m". If false, returns total float hours.
     * @return string|float
     */
    public function calculate(Employee $employee, Carbon|string $startDate, Carbon|string $endDate, bool $returnFormatted = true): string|float
    {
        $stats = $this->getCalculationStats($employee, $startDate, $endDate);
        
        $totalHoursFloat = $stats['adjusted_seconds'] / 3600;

        if ($returnFormatted) {
            $hours = floor($totalHoursFloat);
            $minutes = round(($totalHoursFloat - $hours) * 60);
            return "{$hours} h {$minutes} m";
        }

        return round($totalHoursFloat, 2);
    }

    /**
     * Calculate the average daily supposed hours (rounded to nearest whole number).
     * Formula: Total Supposed Hours / Net Working Days
     * 
     * @return int Average daily hours
     */
    public function calculateAverageDailyHours(Employee $employee, Carbon|string $startDate, Carbon|string $endDate): int
    {
        $stats = $this->getCalculationStats($employee, $startDate, $endDate);
        
        if ($stats['adjusted_days'] == 0) {
            return 0;
        }

        $totalHoursFloat = $stats['adjusted_seconds'] / 3600;
        return (int) round($totalHoursFloat / $stats['adjusted_days']);
    }

    /**
     * Extract the day value from history safely.
     */
    protected function getDayOfWeekValue($day)
    {
        return is_object($day) && property_exists($day, 'value') ? $day->value : $day;
    }
}
