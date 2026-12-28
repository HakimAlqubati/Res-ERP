<?php

namespace Tests\Unit;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\EmployeePeriod;
use App\Models\EmployeePeriodDay;
use App\Models\WorkPeriod;
use App\Modules\HR\Attendance\Contracts\AttendanceRepositoryInterface;
use App\Modules\HR\Attendance\Services\AttendanceConfig;
use App\Modules\HR\Attendance\Services\ShiftResolver;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Tests\TestCase;

class ShiftResolverOpenCheckInTest extends TestCase
{
    private function makeResolver(int $allowedBefore = 2, int $allowedAfter = 2): ShiftResolver
    {
        $config = $this->createMock(AttendanceConfig::class);
        $config->method('getAllowedHoursBefore')->willReturn($allowedBefore);
        $config->method('getAllowedHoursAfter')->willReturn($allowedAfter);

        return new ShiftResolver($config);
    }

    /**
     * @param array<int, array{period: WorkPeriod, days: array<int, string>, start_date?: string, end_date?: ?string}> $periodConfigs
     */
    private function makeEmployee(int $employeeId, array $periodConfigs): Employee
    {
        $employee = new Employee();
        $employee->forceFill(['id' => $employeeId]);

        $employeePeriods = collect($periodConfigs)->map(function (array $cfg) use ($employeeId) {
            $ep = new EmployeePeriod();
            $ep->forceFill([
                'employee_id' => $employeeId,
                'period_id' => $cfg['period']->id,
                'start_date' => $cfg['start_date'] ?? '2026-01-01',
                'end_date' => $cfg['end_date'] ?? null,
            ]);

            $days = collect($cfg['days'])->map(function (string $day) {
                $dayModel = new EmployeePeriodDay();
                $dayModel->forceFill(['day_of_week' => $day]);

                return $dayModel;
            });

            $ep->setRelation('workPeriod', $cfg['period']);
            $ep->setRelation('days', $days);

            return $ep;
        });

        $employee->setRelation('employeePeriods', new EloquentCollection($employeePeriods->all()));
        $employee->setRelation('periodHistories', new EloquentCollection());

        return $employee;
    }

    private function makeWorkPeriod(
        int $id,
        string $startAt,
        string $endAt,
        bool $dayAndNight = false,
        bool $active = true
    ): WorkPeriod {
        $period = new WorkPeriod();
        $period->forceFill([
            'id' => $id,
            'name' => "Period {$id}",
            'start_at' => $startAt,
            'end_at' => $endAt,
            'day_and_night' => $dayAndNight,
            'active' => $active,
        ]);

        return $period;
    }

    private function makeOpenCheckIn(
        int $id,
        int $employeeId,
        int $periodId,
        string $checkDate,
        string $checkTime,
        ?string $realCheckDate = null
    ): Attendance {
        $attendance = new Attendance();
        $attendance->forceFill([
            'id' => $id,
            'employee_id' => $employeeId,
            'period_id' => $periodId,
            'check_date' => $checkDate,
            'real_check_date' => $realCheckDate ?? $checkDate,
            'check_time' => $checkTime,
            'check_type' => 'checkin',
            'accepted' => 1,
        ]);

        return $attendance;
    }

    /**
     * @param array<string, Attendance> $openCheckInsByKey Key format: "{periodId}_{date}"
     */
    private function makeRepository(array $openCheckInsByKey): AttendanceRepositoryInterface
    {
        $repository = $this->createMock(AttendanceRepositoryInterface::class);
        $repository->method('findOpenCheckIn')
            ->willReturnCallback(function (int $employeeId, int $periodId, string $date) use ($openCheckInsByKey) {
                return $openCheckInsByKey["{$periodId}_{$date}"] ?? null;
            });

        $repository->method('getDailyRecords')->willReturn(new Collection());

        return $repository;
    }

    public function test_same_day_shift_with_missed_checkout_yesterday_and_late_checkout_today_resolves_today(): void
    {
        $period = $this->makeWorkPeriod(1, '08:00:00', '16:00:00');
        $employee = $this->makeEmployee(10, [
            ['period' => $period, 'days' => ['wed', 'thu', 'fri']],
        ]);

        $repository = $this->makeRepository([
            '1_2026-04-01' => $this->makeOpenCheckIn(101, 10, 1, '2026-04-01', '08:00:00'),
            '1_2026-04-02' => $this->makeOpenCheckIn(102, 10, 1, '2026-04-02', '08:05:00'),
        ]);

        // 2026-04-02 20:00 is after windowEnd (18:00)
        $result = $this->makeResolver()->resolve($employee, Carbon::parse('2026-04-02 20:00:00'), $repository);

        $this->assertNotNull($result);
        $this->assertSame(1, $result->period->id);
        $this->assertSame('2026-04-02', $result->date);
    }

    public function test_missed_checkout_yesterday_without_checkin_today_does_not_link_to_yesterday(): void
    {
        $period = $this->makeWorkPeriod(1, '08:00:00', '16:00:00');
        $employee = $this->makeEmployee(10, [
            ['period' => $period, 'days' => ['wed', 'thu', 'fri']],
        ]);

        // Only yesterday has an open check-in; today has no check-in
        $repository = $this->makeRepository([
            '1_2026-04-01' => $this->makeOpenCheckIn(101, 10, 1, '2026-04-01', '08:00:00'),
        ]);

        $result = $this->makeResolver()->resolve($employee, Carbon::parse('2026-04-02 20:00:00'), $repository);

        $this->assertNull($result);
    }

    public function test_open_checkin_excluded_when_subsequent_cycle_of_same_shift_started(): void
    {
        // Same-day shift 08:00-12:00 (allowedBefore=1h, allowedAfter=1h -> windowEnd=13:00)
        $morningPeriod = $this->makeWorkPeriod(1, '08:00:00', '12:00:00');
        $employee = $this->makeEmployee(10, [
            ['period' => $morningPeriod, 'days' => ['wed', 'thu']],
        ]);

        $repository = $this->makeRepository([
            '1_2026-04-01' => $this->makeOpenCheckIn(101, 10, 1, '2026-04-01', '11:30:00'),
        ]);

        // 2026-04-02 14:00 is after Thursday's same shift started and ended -> Wednesday's open check-in is excluded
        $result = $this->makeResolver(1, 1)->resolve($employee, Carbon::parse('2026-04-02 14:00:00'), $repository);

        $this->assertNull($result);
    }

    public function test_open_checkin_exceeding_24_hours_on_day_off_is_excluded(): void
    {
        // Only Wednesday is a working day; Thursday is off
        $period = $this->makeWorkPeriod(1, '08:00:00', '16:00:00');
        $employee = $this->makeEmployee(10, [
            ['period' => $period, 'days' => ['wed']],
        ]);

        $repository = $this->makeRepository([
            '1_2026-04-01' => $this->makeOpenCheckIn(101, 10, 1, '2026-04-01', '08:00:00'),
        ]);

        // 24 hours and 1 minute later -> excluded
        $overLimit = $this->makeResolver()->resolve($employee, Carbon::parse('2026-04-02 08:01:00'), $repository);
        $this->assertNull($overLimit);

        // Exactly 24 hours later -> still allowed when no subsequent shift started
        $atLimit = $this->makeResolver()->resolve($employee, Carbon::parse('2026-04-02 08:00:00'), $repository);
        $this->assertNotNull($atLimit);
        $this->assertSame('2026-04-01', $atLimit->date);
    }

    public function test_night_shift_late_checkout_after_grace_resolves_yesterday_night_shift(): void
    {
        $nightPeriod = $this->makeWorkPeriod(5, '22:00:00', '06:00:00', dayAndNight: true);
        $employee = $this->makeEmployee(10, [
            ['period' => $nightPeriod, 'days' => ['wed', 'thu', 'fri']],
        ]);

        $repository = $this->makeRepository([
            '5_2026-04-01' => $this->makeOpenCheckIn(201, 10, 5, '2026-04-01', '22:00:00'),
        ]);

        // windowEnd for 2026-04-01 night shift is 2026-04-02 08:00; checkout is at 10:00
        $result = $this->makeResolver()->resolve($employee, Carbon::parse('2026-04-02 10:00:00'), $repository);

        $this->assertNotNull($result);
        $this->assertSame(5, $result->period->id);
        $this->assertSame('2026-04-01', $result->date);
    }

    public function test_day_shift_overtime_past_midnight_before_next_shift_resolves_day_one(): void
    {
        $dayPeriod = $this->makeWorkPeriod(1, '08:00:00', '17:00:00');
        $employee = $this->makeEmployee(10, [
            ['period' => $dayPeriod, 'days' => ['wed', 'thu', 'fri']],
        ]);

        $repository = $this->makeRepository([
            '1_2026-04-01' => $this->makeOpenCheckIn(301, 10, 1, '2026-04-01', '08:00:00'),
        ]);

        // Checkout at 2026-04-02 01:30 (after windowEnd 19:00, before Day 2 shift start 08:00)
        $result = $this->makeResolver()->resolve($employee, Carbon::parse('2026-04-02 01:30:00'), $repository);

        $this->assertNotNull($result);
        $this->assertSame(1, $result->period->id);
        $this->assertSame('2026-04-01', $result->date);
    }

    public function test_multiple_shifts_same_day_resolves_second_shift_when_both_open(): void
    {
        $shift1 = $this->makeWorkPeriod(1, '08:00:00', '12:00:00');
        $shift2 = $this->makeWorkPeriod(2, '14:00:00', '18:00:00');
        $employee = $this->makeEmployee(10, [
            ['period' => $shift1, 'days' => ['wed', 'thu']],
            ['period' => $shift2, 'days' => ['wed', 'thu']],
        ]);

        $repository = $this->makeRepository([
            '1_2026-04-02' => $this->makeOpenCheckIn(401, 10, 1, '2026-04-02', '08:00:00'),
            '2_2026-04-02' => $this->makeOpenCheckIn(402, 10, 2, '2026-04-02', '14:00:00'),
        ]);

        // Checkout at 20:30 (after shift2 windowEnd 19:00)
        $result = $this->makeResolver(1, 1)->resolve($employee, Carbon::parse('2026-04-02 20:30:00'), $repository);

        $this->assertNotNull($result);
        $this->assertSame(2, $result->period->id);
        $this->assertSame('2026-04-02', $result->date);
    }

    public function test_normal_punch_within_allowed_window_keeps_standard_behavior(): void
    {
        $period = $this->makeWorkPeriod(1, '08:00:00', '16:00:00');
        $employee = $this->makeEmployee(10, [
            ['period' => $period, 'days' => ['wed', 'thu']],
        ]);

        $repository = $this->createMock(AttendanceRepositoryInterface::class);
        $repository->expects($this->never())->method('findOpenCheckIn');

        // 17:30 is within allowedAfter (16:00 + 2h = 18:00)
        $result = $this->makeResolver()->resolve($employee, Carbon::parse('2026-04-02 17:30:00'), $repository);

        $this->assertNotNull($result);
        $this->assertSame(1, $result->period->id);
        $this->assertSame('2026-04-02', $result->date);
    }

    public function test_explicit_period_id_is_respected_in_open_checkin_fallback(): void
    {
        $shift1 = $this->makeWorkPeriod(1, '08:00:00', '12:00:00');
        $shift2 = $this->makeWorkPeriod(2, '14:00:00', '18:00:00');
        $employee = $this->makeEmployee(10, [
            ['period' => $shift1, 'days' => ['thu']],
            ['period' => $shift2, 'days' => ['thu']],
        ]);

        $repository = $this->makeRepository([
            '1_2026-04-02' => $this->makeOpenCheckIn(501, 10, 1, '2026-04-02', '08:00:00'),
        ]);

        // Request explicitly asks for period 2 at 13:30 (before shift2 starts at 14:00) -> must not return period 1
        $wrongPeriodResult = $this->makeResolver(0, 1)->resolve(
            $employee,
            Carbon::parse('2026-04-02 13:30:00'),
            $repository,
            periodId: 2
        );
        $this->assertNull($wrongPeriodResult);

        // Request explicitly asks for period 1 at 13:30 -> returns period 1
        $matchingPeriodResult = $this->makeResolver(0, 1)->resolve(
            $employee,
            Carbon::parse('2026-04-02 13:30:00'),
            $repository,
            periodId: 1
        );
        $this->assertNotNull($matchingPeriodResult);
        $this->assertSame(1, $matchingPeriodResult->period->id);
    }

    public function test_future_open_checkin_is_excluded(): void
    {
        $period = $this->makeWorkPeriod(1, '08:00:00', '16:00:00');
        $employee = $this->makeEmployee(10, [
            ['period' => $period, 'days' => ['thu', 'fri']],
        ]);

        // Open check-in is on Friday 08:00, which is AFTER the punch time Thursday 20:00
        $repository = $this->makeRepository([
            '1_2026-04-03' => $this->makeOpenCheckIn(601, 10, 1, '2026-04-03', '08:00:00'),
        ]);

        $result = $this->makeResolver()->resolve($employee, Carbon::parse('2026-04-02 20:00:00'), $repository);

        $this->assertNull($result);
    }

    public function test_different_shift_period_does_not_exclude_open_checkin_of_first_shift(): void
    {
        $shift1 = $this->makeWorkPeriod(1, '08:00:00', '12:00:00');
        $shift2 = $this->makeWorkPeriod(2, '14:00:00', '18:00:00');
        $employee = $this->makeEmployee(10, [
            ['period' => $shift1, 'days' => ['thu']],
            ['period' => $shift2, 'days' => ['thu']],
        ]);

        $repository = $this->makeRepository([
            '1_2026-04-02' => $this->makeOpenCheckIn(701, 10, 1, '2026-04-02', '08:00:00'),
        ]);

        // Before shift2 starts (13:30) -> links to shift1
        $beforeShift2 = $this->makeResolver(0, 1)->resolve($employee, Carbon::parse('2026-04-02 13:30:00'), $repository);
        $this->assertNotNull($beforeShift2);
        $this->assertSame(1, $beforeShift2->period->id);

        // Even at 20:30 (outside shift2 window), shift2 is a different period so it does NOT block shift1's open check-in
        $afterShift2 = $this->makeResolver(0, 1)->resolve($employee, Carbon::parse('2026-04-02 20:30:00'), $repository);
        $this->assertNotNull($afterShift2);
        $this->assertSame(1, $afterShift2->period->id);
    }

    public function test_overnight_shift_is_not_affected_by_same_day_guards(): void
    {
        $nightPeriod = $this->makeWorkPeriod(5, '22:00:00', '06:00:00', dayAndNight: true);
        $dayPeriod = $this->makeWorkPeriod(6, '08:00:00', '12:00:00');
        $employee = $this->makeEmployee(10, [
            ['period' => $nightPeriod, 'days' => ['wed', 'thu']],
            ['period' => $dayPeriod, 'days' => ['thu']],
        ]);

        $repository = $this->makeRepository([
            '5_2026-04-01' => $this->makeOpenCheckIn(750, 10, 5, '2026-04-01', '22:00:00'),
        ]);

        // Checkout at 2026-04-02 15:00 (after night windowEnd 08:00 and after dayPeriod 08:00-12:00)
        // Overnight shift must still resolve untouched
        $result = $this->makeResolver(2, 2)->resolve($employee, Carbon::parse('2026-04-02 15:00:00'), $repository);

        $this->assertNotNull($result);
        $this->assertSame(5, $result->period->id);
        $this->assertSame('2026-04-01', $result->date);
    }

    public function test_night_shift_checkin_after_midnight_without_real_check_date_still_resolves(): void
    {
        $nightPeriod = $this->makeWorkPeriod(5, '22:00:00', '06:00:00', dayAndNight: true);
        $employee = $this->makeEmployee(10, [
            ['period' => $nightPeriod, 'days' => ['wed', 'thu']],
        ]);

        $openCheckIn = new Attendance();
        $openCheckIn->forceFill([
            'id' => 801,
            'employee_id' => 10,
            'period_id' => 5,
            'check_date' => '2026-04-01',
            'real_check_date' => null,
            'check_time' => '00:30:00',
            'check_type' => 'checkin',
            'accepted' => 1,
        ]);

        $repository = $this->makeRepository([
            '5_2026-04-01' => $openCheckIn,
        ]);

        // 2026-04-02 10:00 is 9.5h after 2026-04-02 00:30 (would look like 33.5h if parsed on 2026-04-01)
        $result = $this->makeResolver()->resolve($employee, Carbon::parse('2026-04-02 10:00:00'), $repository);

        $this->assertNotNull($result);
        $this->assertSame(5, $result->period->id);
        $this->assertSame('2026-04-01', $result->date);
    }

    public function test_same_start_time_open_checkins_select_latest_actual_checkin_time(): void
    {
        $shiftA = $this->makeWorkPeriod(1, '08:00:00', '12:00:00');
        $shiftB = $this->makeWorkPeriod(2, '08:00:00', '16:00:00');
        $employee = $this->makeEmployee(10, [
            ['period' => $shiftA, 'days' => ['thu']],
            ['period' => $shiftB, 'days' => ['thu']],
        ]);

        $repository = $this->makeRepository([
            '1_2026-04-02' => $this->makeOpenCheckIn(901, 10, 1, '2026-04-02', '08:00:00'),
            '2_2026-04-02' => $this->makeOpenCheckIn(902, 10, 2, '2026-04-02', '08:45:00'),
        ]);

        // 20:00 is outside both windows -> picks shiftB with latest check-in time (08:45)
        $result = $this->makeResolver()->resolve($employee, Carbon::parse('2026-04-02 20:00:00'), $repository);

        $this->assertNotNull($result);
        $this->assertSame(2, $result->period->id);
    }

    public function test_overlapping_shift_does_not_falsely_exclude_active_open_checkin(): void
    {
        $shiftA = $this->makeWorkPeriod(1, '08:00:00', '16:00:00');
        $shiftB = $this->makeWorkPeriod(2, '10:00:00', '14:00:00');
        $employee = $this->makeEmployee(10, [
            ['period' => $shiftA, 'days' => ['thu']],
            ['period' => $shiftB, 'days' => ['thu']],
        ]);

        $repository = $this->makeRepository([
            '1_2026-04-02' => $this->makeOpenCheckIn(950, 10, 1, '2026-04-02', '08:00:00'),
        ]);

        // 19:00 is outside both windows; Shift B (10:00-14:00) overlapped Shift A and is not a subsequent cycle
        $result = $this->makeResolver()->resolve($employee, Carbon::parse('2026-04-02 19:00:00'), $repository);

        $this->assertNotNull($result);
        $this->assertSame(1, $result->period->id);
        $this->assertSame('2026-04-02', $result->date);
    }

    public function test_early_pre_midnight_checkin_without_real_check_date_still_resolves(): void
    {
        $midnightShift = $this->makeWorkPeriod(6, '00:00:00', '08:00:00');
        $employee = $this->makeEmployee(10, [
            ['period' => $midnightShift, 'days' => ['thu']],
        ]);

        $openCheckIn = new Attendance();
        $openCheckIn->forceFill([
            'id' => 960,
            'employee_id' => 10,
            'period_id' => 6,
            'check_date' => '2026-04-02',
            'real_check_date' => null,
            'check_time' => '23:30:00',
            'check_type' => 'checkin',
            'accepted' => 1,
        ]);

        $repository = $this->makeRepository([
            '6_2026-04-02' => $openCheckIn,
        ]);

        // Checked in at 2026-04-01 23:30 (within allowedBefore=2h), checks out late at 2026-04-02 11:00
        $result = $this->makeResolver(2, 2)->resolve($employee, Carbon::parse('2026-04-02 11:00:00'), $repository);

        $this->assertNotNull($result);
        $this->assertSame(6, $result->period->id);
        $this->assertSame('2026-04-02', $result->date);
    }

    public function test_datetime_string_and_carbon_immutable_real_check_date_are_parsed_safely(): void
    {
        $period = $this->makeWorkPeriod(1, '08:00:00', '16:00:00');
        $employee = $this->makeEmployee(10, [
            ['period' => $period, 'days' => ['thu']],
        ]);

        $stringDateCheckIn = new Attendance();
        $stringDateCheckIn->forceFill([
            'id' => 970,
            'employee_id' => 10,
            'period_id' => 1,
            'check_date' => '2026-04-02 00:00:00',
            'real_check_date' => '2026-04-02 00:00:00',
            'check_time' => '08:00:00',
            'check_type' => 'checkin',
            'accepted' => 1,
        ]);

        $repo1 = $this->makeRepository(['1_2026-04-02' => $stringDateCheckIn]);
        $result1 = $this->makeResolver()->resolve($employee, Carbon::parse('2026-04-02 20:00:00'), $repo1);
        $this->assertNotNull($result1);
        $this->assertSame('2026-04-02', $result1->date);

        $immutableDateCheckIn = new Attendance();
        $immutableDateCheckIn->forceFill([
            'id' => 971,
            'employee_id' => 10,
            'period_id' => 1,
            'check_date' => '2026-04-02',
            'real_check_date' => \Carbon\CarbonImmutable::parse('2026-04-02'),
            'check_time' => '08:00:00',
            'check_type' => 'checkin',
            'accepted' => 1,
        ]);

        $repo2 = $this->makeRepository(['1_2026-04-02' => $immutableDateCheckIn]);
        $result2 = $this->makeResolver()->resolve($employee, Carbon::parse('2026-04-02 20:00:00'), $repo2);
        $this->assertNotNull($result2);
        $this->assertSame('2026-04-02', $result2->date);
    }
}
