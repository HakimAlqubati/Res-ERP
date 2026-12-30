<?php

namespace Tests\Unit;

use App\Enums\HR\Attendance\AttendanceReportStatus;
use App\Modules\HR\AttendanceReports\Calculators\TotalSupposedHoursCalculator;
use PHPUnit\Framework\TestCase;

class TotalSupposedHoursCalculatorTest extends TestCase
{
    public function test_empty_days_returns_zero_deduction(): void
    {
        $result = TotalSupposedHoursCalculator::calculateAutoWeeklyLeaveDeduction([]);

        $this->assertSame(['seconds' => 0, 'days' => 0], $result);
    }

    public function test_fewer_than_seven_effective_days_returns_zero_deduction(): void
    {
        $days = array_fill(0, 6, [
            'day_status' => AttendanceReportStatus::Present->value,
            'daily_supposed_seconds' => 36000,
        ]);

        $result = TotalSupposedHoursCalculator::calculateAutoWeeklyLeaveDeduction($days);

        $this->assertSame(['seconds' => 0, 'days' => 0], $result);
    }

    public function test_excludes_no_periods_and_terminated_days_before_chunking(): void
    {
        // 6 no_periods + 24 scheduled (12h) = 24 effective days -> 3 full weeks (36h)
        $days = array_merge(
            array_fill(0, 6, [
                'day_status' => AttendanceReportStatus::NoPeriods->value,
                'daily_supposed_seconds' => 0,
            ]),
            array_fill(0, 24, [
                'day_status' => AttendanceReportStatus::Present->value,
                'daily_supposed_seconds' => 43200,
            ])
        );

        $result = TotalSupposedHoursCalculator::calculateAutoWeeklyLeaveDeduction($days);

        $this->assertSame(['seconds' => 3 * 43200, 'days' => 3], $result);

        // 15 scheduled (7h) + 15 terminated = 15 effective days -> 2 full weeks (14h)
        $terminatedMonth = array_merge(
            array_fill(0, 15, [
                'day_status' => AttendanceReportStatus::Present->value,
                'daily_supposed_seconds' => 25200,
            ]),
            array_fill(0, 15, [
                'day_status' => AttendanceReportStatus::Terminated->value,
            ])
        );

        $termResult = TotalSupposedHoursCalculator::calculateAutoWeeklyLeaveDeduction($terminatedMonth);

        $this->assertSame(['seconds' => 2 * 25200, 'days' => 2], $termResult);
    }

    public function test_leave_on_seventh_day_deducts_last_scheduled_day_in_chunk(): void
    {
        // 6 scheduled days (8h, 8h, 8h, 8h, 8h, 10h) + 1 leave day on day 7
        $days = [
            ['day_status' => AttendanceReportStatus::Present->value, 'daily_supposed_seconds' => 28800],
            ['day_status' => AttendanceReportStatus::Present->value, 'daily_supposed_seconds' => 28800],
            ['day_status' => AttendanceReportStatus::Present->value, 'daily_supposed_seconds' => 28800],
            ['day_status' => AttendanceReportStatus::Present->value, 'daily_supposed_seconds' => 28800],
            ['day_status' => AttendanceReportStatus::Present->value, 'daily_supposed_seconds' => 28800],
            ['day_status' => AttendanceReportStatus::Present->value, 'daily_supposed_seconds' => 36000],
            ['day_status' => AttendanceReportStatus::Leave->value],
        ];

        $result = TotalSupposedHoursCalculator::calculateAutoWeeklyLeaveDeduction($days);

        $this->assertSame(['seconds' => 36000, 'days' => 1], $result);
    }

    public function test_full_week_of_leave_deducts_zero_and_does_not_consume_cap(): void
    {
        // Week 1: 7 leave days (0 deduction), Week 2: 7 scheduled days (12h)
        $days = array_merge(
            array_fill(0, 7, ['day_status' => AttendanceReportStatus::Leave->value]),
            array_fill(0, 7, [
                'day_status' => AttendanceReportStatus::Present->value,
                'daily_supposed_seconds' => 43200,
            ])
        );

        $result = TotalSupposedHoursCalculator::calculateAutoWeeklyLeaveDeduction($days, 1);

        $this->assertSame(['seconds' => 43200, 'days' => 1], $result);
    }

    public function test_respects_max_leave_days_cap_including_zero_and_negative(): void
    {
        $days = array_fill(0, 30, [
            'day_status' => AttendanceReportStatus::Present->value,
            'daily_supposed_seconds' => 25200, // 7h
        ]);

        $this->assertSame(
            ['seconds' => 4 * 25200, 'days' => 4],
            TotalSupposedHoursCalculator::calculateAutoWeeklyLeaveDeduction($days, null)
        );
        $this->assertSame(
            ['seconds' => 3 * 25200, 'days' => 3],
            TotalSupposedHoursCalculator::calculateAutoWeeklyLeaveDeduction($days, 3)
        );
        $this->assertSame(
            ['seconds' => 0, 'days' => 0],
            TotalSupposedHoursCalculator::calculateAutoWeeklyLeaveDeduction($days, 0)
        );
        $this->assertSame(
            ['seconds' => 0, 'days' => 0],
            TotalSupposedHoursCalculator::calculateAutoWeeklyLeaveDeduction($days, -2)
        );
    }

    public function test_ignores_non_day_metadata_entries(): void
    {
        $report = array_fill(0, 7, [
            'day_status' => AttendanceReportStatus::Present->value,
            'daily_supposed_seconds' => 36000,
        ]);
        $report['statistics'] = ['total_days' => 7];
        $report['total_duration_hours'] = 70;

        $result = TotalSupposedHoursCalculator::calculateAutoWeeklyLeaveDeduction($report);

        $this->assertSame(['seconds' => 36000, 'days' => 1], $result);
    }
}
