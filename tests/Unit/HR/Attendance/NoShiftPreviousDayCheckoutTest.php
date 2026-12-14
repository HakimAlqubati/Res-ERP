<?php

namespace Tests\Unit\HR\Attendance;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\WorkPeriod;
use App\Modules\HR\Attendance\Actions\CreateMissedCheckoutRequestAction;
use App\Modules\HR\Attendance\Actions\DetermineCheckTypeAction;
use App\Modules\HR\Attendance\Contracts\AttendanceRepositoryInterface;
use App\Modules\HR\Attendance\Contracts\ShiftResolverInterface;
use App\Modules\HR\Attendance\DTOs\AttendanceContextDTO;
use App\Modules\HR\Attendance\DTOs\ShiftInfoDTO;
use App\Modules\HR\Attendance\Enums\AttendanceStatus;
use App\Modules\HR\Attendance\Enums\CheckType;
use App\Modules\HR\Attendance\Events\CheckInRecorded;
use App\Modules\HR\Attendance\Events\CheckOutRecorded;
use App\Modules\HR\Attendance\Exceptions\NoShiftFoundException;
use App\Modules\HR\Attendance\Services\AttendanceCalculator;
use App\Modules\HR\Attendance\Services\AttendanceConfig;
use App\Modules\HR\Attendance\Services\AttendanceHandler;
use Carbon\Carbon;
use Illuminate\Support\Facades\Event;
use Mockery;
use Tests\TestCase;

class NoShiftPreviousDayCheckoutTest extends TestCase
{
    public function test_auto_checkout_after_midnight_closes_previous_day_no_shift_checkin_even_when_next_day_has_shift(): void
    {
        Event::fake([CheckInRecorded::class, CheckOutRecorded::class]);

        $employee = $this->makeEmployee(10);
        $openCheckIn = $this->makeOpenNoShiftCheckIn(100, 10, '2026-05-01', '20:00:00', 'fri');

        $shiftResolver = Mockery::mock(ShiftResolverInterface::class);
        $shiftResolver->shouldReceive('resolve')->once()->andReturn(null);
        $shiftResolver->shouldReceive('hasShiftOnDate')->once()->andReturn(true);

        $capturedPayload = null;
        $repository = Mockery::mock(AttendanceRepositoryInterface::class);
        $repository->shouldReceive('findRecentOpenNoShiftCheckIn')
            ->once()
            ->with(10, Mockery::type(Carbon::class))
            ->andReturn($openCheckIn);
        $repository->shouldReceive('create')
            ->once()
            ->andReturnUsing(function (array $data) use (&$capturedPayload) {
                $capturedPayload = $data;
                return $this->makePersistedRecord($data, 101);
            });

        $handler = $this->makeHandler($shiftResolver, $repository);
        $context = AttendanceContextDTO::fromPayload($employee, [
            'employee_id' => 10,
            'date_time' => '2026-05-02 01:00:00',
            'attendance_type' => 'rfid',
        ]);

        $result = $handler->handle($context);

        $this->assertTrue($result->success);
        $this->assertNull($capturedPayload['period_id']);
        $this->assertSame('2026-05-01', $capturedPayload['check_date']);
        $this->assertSame('fri', $capturedPayload['day']);
        $this->assertSame('2026-05-02', $capturedPayload['real_check_date']);
        $this->assertSame('01:00:00', $capturedPayload['check_time']);
        $this->assertSame(CheckType::CHECKOUT->value, $capturedPayload['check_type']);
        $this->assertSame(AttendanceStatus::NO_SHIFT->value, $capturedPayload['status']);
        $this->assertSame(100, $capturedPayload['checkinrecord_id']);

        Event::assertDispatched(CheckOutRecorded::class, fn ($event) => $event->actualMinutes === 300);
    }

    public function test_explicit_checkout_request_after_midnight_closes_previous_day_no_shift_checkin(): void
    {
        Event::fake([CheckInRecorded::class, CheckOutRecorded::class]);

        $employee = $this->makeEmployee(11);
        $openCheckIn = $this->makeOpenNoShiftCheckIn(102, 11, '2026-05-01', '21:00:00', 'fri');

        $shiftResolver = Mockery::mock(ShiftResolverInterface::class);
        $shiftResolver->shouldReceive('resolve')->once()->andReturn(null);
        $shiftResolver->shouldReceive('hasShiftOnDate')->once()->andReturn(true);

        $capturedPayload = null;
        $repository = Mockery::mock(AttendanceRepositoryInterface::class);
        $repository->shouldReceive('findRecentOpenNoShiftCheckIn')
            ->once()
            ->andReturn($openCheckIn);
        $repository->shouldReceive('create')
            ->once()
            ->andReturnUsing(function (array $data) use (&$capturedPayload) {
                $capturedPayload = $data;
                return $this->makePersistedRecord($data, 103);
            });

        $handler = $this->makeHandler($shiftResolver, $repository);
        $context = AttendanceContextDTO::fromPayload($employee, [
            'employee_id' => 11,
            'date_time' => '2026-05-02 02:00:00',
            'type' => 'checkout',
            'attendance_type' => 'request',
        ]);

        $result = $handler->handle($context);

        $this->assertTrue($result->success);
        $this->assertNull($capturedPayload['period_id']);
        $this->assertSame('2026-05-01', $capturedPayload['check_date']);
        $this->assertSame('2026-05-02', $capturedPayload['real_check_date']);
        $this->assertSame(102, $capturedPayload['checkinrecord_id']);
    }

    public function test_explicit_checkout_inside_next_day_shift_window_falls_back_to_previous_day_no_shift_checkin(): void
    {
        Event::fake([CheckInRecorded::class, CheckOutRecorded::class]);

        $employee = $this->makeEmployee(12);
        $openCheckIn = $this->makeOpenNoShiftCheckIn(104, 12, '2026-05-01', '22:00:00', 'fri');
        $nextDayShift = $this->makeShiftInfo(5, '2026-05-02', 'sat', '08:00:00', '16:00:00');

        $shiftResolver = Mockery::mock(ShiftResolverInterface::class);
        $shiftResolver->shouldReceive('resolve')->once()->andReturn($nextDayShift);

        $capturedPayload = null;
        $repository = Mockery::mock(AttendanceRepositoryInterface::class);
        $repository->shouldReceive('findOpenCheckIn')
            ->once()
            ->with(12, 5, '2026-05-02')
            ->andReturn(null);
        $repository->shouldReceive('findRecentOpenNoShiftCheckIn')
            ->once()
            ->with(12, Mockery::type(Carbon::class))
            ->andReturn($openCheckIn);
        $repository->shouldReceive('create')
            ->once()
            ->andReturnUsing(function (array $data) use (&$capturedPayload) {
                $capturedPayload = $data;
                return $this->makePersistedRecord($data, 105);
            });

        $handler = $this->makeHandler($shiftResolver, $repository);
        $context = AttendanceContextDTO::fromPayload($employee, [
            'employee_id' => 12,
            'date_time' => '2026-05-02 07:00:00',
            'type' => 'checkout',
            'attendance_type' => 'request',
        ]);

        $result = $handler->handle($context);

        $this->assertTrue($result->success);
        $this->assertNull($capturedPayload['period_id']);
        $this->assertSame('2026-05-01', $capturedPayload['check_date']);
        $this->assertSame('2026-05-02', $capturedPayload['real_check_date']);
        $this->assertSame(AttendanceStatus::NO_SHIFT->value, $capturedPayload['status']);
        $this->assertSame(104, $capturedPayload['checkinrecord_id']);
    }

    public function test_auto_checkout_late_day_one_closes_day_one_no_shift_even_when_next_day_shift_window_overlaps(): void
    {
        Event::fake([CheckInRecorded::class, CheckOutRecorded::class]);

        $employee = $this->makeEmployee(13);
        $openCheckIn = $this->makeOpenNoShiftCheckIn(106, 13, '2026-05-01', '18:00:00', 'fri');
        $tomorrowMidnightShift = $this->makeShiftInfo(6, '2026-05-02', 'sat', '00:00:00', '08:00:00');

        $shiftResolver = Mockery::mock(ShiftResolverInterface::class);
        $shiftResolver->shouldReceive('resolve')->once()->andReturn($tomorrowMidnightShift);

        $capturedPayload = null;
        $repository = Mockery::mock(AttendanceRepositoryInterface::class);
        $repository->shouldReceive('findOpenCheckIn')
            ->once()
            ->with(13, 6, '2026-05-02')
            ->andReturn(null);
        $repository->shouldReceive('findOpenNoShiftCheckIn')
            ->once()
            ->with(13, '2026-05-01')
            ->andReturn($openCheckIn);
        $repository->shouldReceive('create')
            ->once()
            ->andReturnUsing(function (array $data) use (&$capturedPayload) {
                $capturedPayload = $data;
                return $this->makePersistedRecord($data, 107);
            });

        $handler = $this->makeHandler($shiftResolver, $repository);
        $context = AttendanceContextDTO::fromPayload($employee, [
            'employee_id' => 13,
            'date_time' => '2026-05-01 23:00:00',
            'attendance_type' => 'rfid',
        ]);

        $result = $handler->handle($context);

        $this->assertTrue($result->success);
        $this->assertNull($capturedPayload['period_id']);
        $this->assertSame('2026-05-01', $capturedPayload['check_date']);
        $this->assertSame(CheckType::CHECKOUT->value, $capturedPayload['check_type']);
        $this->assertSame(106, $capturedPayload['checkinrecord_id']);
    }

    public function test_auto_checkin_on_next_day_inside_next_day_shift_still_checks_in_to_new_shift(): void
    {
        Event::fake([CheckInRecorded::class, CheckOutRecorded::class]);

        $employee = $this->makeEmployee(14);
        $nextDayShift = $this->makeShiftInfo(7, '2026-05-02', 'sat', '08:00:00', '16:00:00');

        $shiftResolver = Mockery::mock(ShiftResolverInterface::class);
        $shiftResolver->shouldReceive('resolve')->once()->andReturn($nextDayShift);

        $capturedPayload = null;
        $repository = Mockery::mock(AttendanceRepositoryInterface::class);
        $repository->shouldReceive('findOpenCheckIn')
            ->once()
            ->with(14, 7, '2026-05-02')
            ->andReturn(null);
        $repository->shouldNotReceive('findRecentOpenNoShiftCheckIn');
        $repository->shouldReceive('create')
            ->once()
            ->andReturnUsing(function (array $data) use (&$capturedPayload) {
                $capturedPayload = $data;
                return $this->makePersistedRecord($data, 108);
            });

        $handler = $this->makeHandler($shiftResolver, $repository);
        $context = AttendanceContextDTO::fromPayload($employee, [
            'employee_id' => 14,
            'date_time' => '2026-05-02 08:00:00',
            'attendance_type' => 'rfid',
        ]);

        $result = $handler->handle($context);

        $this->assertTrue($result->success);
        $this->assertSame(7, $capturedPayload['period_id']);
        $this->assertSame('2026-05-02', $capturedPayload['check_date']);
        $this->assertSame(CheckType::CHECKIN->value, $capturedPayload['check_type']);
    }

    public function test_explicit_checkin_outside_next_day_shift_window_still_throws_no_shift_found(): void
    {
        $employee = $this->makeEmployee(15);

        $shiftResolver = Mockery::mock(ShiftResolverInterface::class);
        $shiftResolver->shouldReceive('resolve')->once()->andReturn(null);
        $shiftResolver->shouldReceive('hasShiftOnDate')->once()->andReturn(true);

        $repository = Mockery::mock(AttendanceRepositoryInterface::class);
        $repository->shouldNotReceive('findRecentOpenNoShiftCheckIn');

        $handler = $this->makeHandler($shiftResolver, $repository);
        $context = AttendanceContextDTO::fromPayload($employee, [
            'employee_id' => 15,
            'date_time' => '2026-05-02 01:00:00',
            'type' => 'checkin',
            'attendance_type' => 'rfid',
        ]);

        $this->expectException(NoShiftFoundException::class);
        $handler->handle($context);
    }

    public function test_outside_shift_window_without_open_no_shift_checkin_still_throws_no_shift_found(): void
    {
        $employee = $this->makeEmployee(16);

        $shiftResolver = Mockery::mock(ShiftResolverInterface::class);
        $shiftResolver->shouldReceive('resolve')->once()->andReturn(null);
        $shiftResolver->shouldReceive('hasShiftOnDate')->once()->andReturn(true);

        $repository = Mockery::mock(AttendanceRepositoryInterface::class);
        $repository->shouldReceive('findRecentOpenNoShiftCheckIn')->once()->andReturn(null);

        $handler = $this->makeHandler($shiftResolver, $repository);
        $context = AttendanceContextDTO::fromPayload($employee, [
            'employee_id' => 16,
            'date_time' => '2026-05-02 01:00:00',
            'attendance_type' => 'rfid',
        ]);

        $this->expectException(NoShiftFoundException::class);
        $handler->handle($context);
    }

    public function test_explicit_checkout_closes_next_day_shift_when_next_day_shift_has_open_checkin(): void
    {
        Event::fake([CheckInRecorded::class, CheckOutRecorded::class]);

        $employee = $this->makeEmployee(17);
        $nextDayShift = $this->makeShiftInfo(8, '2026-05-02', 'sat', '08:00:00', '16:00:00');
        $openShiftCheckIn = new Attendance([
            'employee_id' => 17,
            'period_id' => 8,
            'check_date' => '2026-05-02',
            'check_time' => '08:00:00',
            'day' => 'sat',
            'check_type' => CheckType::CHECKIN->value,
        ]);
        $openShiftCheckIn->id = 200;

        $shiftResolver = Mockery::mock(ShiftResolverInterface::class);
        $shiftResolver->shouldReceive('resolve')->once()->andReturn($nextDayShift);

        $capturedPayload = null;
        $repository = Mockery::mock(AttendanceRepositoryInterface::class);
        $repository->shouldReceive('findOpenCheckIn')
            ->once()
            ->with(17, 8, '2026-05-02')
            ->andReturn($openShiftCheckIn);
        $repository->shouldNotReceive('findRecentOpenNoShiftCheckIn');
        $repository->shouldReceive('create')
            ->once()
            ->andReturnUsing(function (array $data) use (&$capturedPayload) {
                $capturedPayload = $data;
                return $this->makePersistedRecord($data, 201);
            });

        $handler = $this->makeHandler($shiftResolver, $repository);
        $context = AttendanceContextDTO::fromPayload($employee, [
            'employee_id' => 17,
            'date_time' => '2026-05-02 16:00:00',
            'type' => 'checkout',
            'attendance_type' => 'rfid',
        ]);

        $result = $handler->handle($context);

        $this->assertTrue($result->success);
        $this->assertSame(8, $capturedPayload['period_id']);
        $this->assertSame('2026-05-02', $capturedPayload['check_date']);
        $this->assertSame(200, $capturedPayload['checkinrecord_id']);
    }

    public function test_determine_check_type_action_attaches_previous_day_no_shift_checkin_for_explicit_checkout(): void
    {
        $employee = $this->makeEmployee(18);
        $openCheckIn = $this->makeOpenNoShiftCheckIn(300, 18, '2026-05-01', '22:00:00', 'fri');

        $repository = Mockery::mock(AttendanceRepositoryInterface::class);
        $repository->shouldReceive('findRecentOpenNoShiftCheckIn')
            ->once()
            ->with(18, Mockery::type(Carbon::class))
            ->andReturn($openCheckIn);

        $action = new DetermineCheckTypeAction($repository);
        $context = AttendanceContextDTO::fromPayload($employee, [
            'employee_id' => 18,
            'date_time' => '2026-05-02 01:30:00',
            'type' => 'checkout',
            'attendance_type' => 'rfid',
        ]);

        $resolved = $action->execute($context);

        $this->assertSame(CheckType::CHECKOUT, $resolved->checkType);
        $this->assertSame('2026-05-01', $resolved->shiftDate);
        $this->assertSame('fri', $resolved->shiftDayName);
        $this->assertSame(300, $resolved->lastCheckIn?->id);
    }

    public function test_determine_check_type_action_auto_detect_without_shift_preserves_same_day_lookup(): void
    {
        $employee = $this->makeEmployee(19);

        $repository = Mockery::mock(AttendanceRepositoryInterface::class);
        $repository->shouldReceive('findOpenNoShiftCheckIn')
            ->once()
            ->with(19, '2026-05-02')
            ->andReturn(null);
        $repository->shouldNotReceive('findRecentOpenNoShiftCheckIn');

        $action = new DetermineCheckTypeAction($repository);
        $context = AttendanceContextDTO::fromPayload($employee, [
            'employee_id' => 19,
            'date_time' => '2026-05-02 09:00:00',
            'attendance_type' => 'rfid',
        ]);

        $resolved = $action->execute($context);

        $this->assertSame(CheckType::CHECKIN, $resolved->checkType);
        $this->assertNull($resolved->lastCheckIn);
    }

    private function makeHandler(
        ShiftResolverInterface $shiftResolver,
        AttendanceRepositoryInterface $repository
    ): AttendanceHandler {
        $config = Mockery::mock(AttendanceConfig::class);
        $config->shouldReceive('isNoShiftAttendanceAllowed')->andReturn(true);
        $config->shouldReceive('getGraceMinutes')->andReturn(0);
        $config->shouldReceive('getLateArrivalGraceMinutes')->andReturn(10);
        $config->shouldReceive('getEarlyDepartureGraceMinutes')->andReturn(0);

        return new AttendanceHandler(
            shiftResolver: $shiftResolver,
            determineCheckType: new DetermineCheckTypeAction($repository),
            calculator: new AttendanceCalculator($config),
            repository: $repository,
            createMissedCheckoutRequest: Mockery::mock(CreateMissedCheckoutRequestAction::class),
            config: $config,
        );
    }

    private function makeEmployee(int $id): Employee
    {
        $employee = new Employee(['branch_id' => 1]);
        $employee->id = $id;
        return $employee;
    }

    private function makeOpenNoShiftCheckIn(
        int $id,
        int $employeeId,
        string $date,
        string $time,
        string $day
    ): Attendance {
        $record = new Attendance([
            'employee_id' => $employeeId,
            'period_id' => null,
            'check_date' => $date,
            'real_check_date' => $date,
            'check_time' => $time,
            'day' => $day,
            'check_type' => CheckType::CHECKIN->value,
            'status' => AttendanceStatus::NO_SHIFT->value,
            'accepted' => 1,
        ]);
        $record->id = $id;
        return $record;
    }

    private function makeShiftInfo(
        int $periodId,
        string $date,
        string $dayName,
        string $startAt,
        string $endAt
    ): ShiftInfoDTO {
        $period = new WorkPeriod(['start_at' => $startAt, 'end_at' => $endAt]);
        $period->id = $periodId;

        $start = Carbon::parse("$date $startAt");
        $end = Carbon::parse("$date $endAt");

        return new ShiftInfoDTO(
            period: $period,
            date: $date,
            dayName: $dayName,
            start: $start,
            end: $end,
            windowStart: $start->copy()->subHours(2),
            windowEnd: $end->copy()->addHours(2),
        );
    }

    private function makePersistedRecord(array $data, int $id): Attendance
    {
        $record = Mockery::mock(Attendance::class)->makePartial();
        $record->forceFill($data);
        $record->id = $id;
        $record->shouldReceive('fresh')->andReturn($record);
        return $record;
    }
}
