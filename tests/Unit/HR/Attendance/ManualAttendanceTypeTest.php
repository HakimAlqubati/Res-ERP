<?php

namespace Tests\Unit\HR\Attendance;

use App\Models\Employee;
use App\Models\WorkPeriod;
use App\Modules\HR\Attendance\Actions\ResolveEmployeeAction;
use App\Modules\HR\Attendance\Contracts\ShiftResolverInterface;
use App\Modules\HR\Attendance\DTOs\ShiftInfoDTO;
use App\Modules\HR\Attendance\Events\AttendanceRejected;
use App\Modules\HR\Attendance\Exceptions\TypeRequiredException;
use App\Modules\HR\Attendance\Services\AttendanceConfig;
use App\Modules\HR\Attendance\Services\AttendanceHandler;
use App\Modules\HR\Attendance\Services\AttendanceService;
use App\Modules\HR\Attendance\Services\AttendanceValidator;
use App\Modules\HR\Attendance\Services\Validator\Rules\ManualAttendanceTypeRule;
use App\Modules\HR\Attendance\Services\Validator\ValidationContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\Event;
use Mockery;
use Tests\TestCase;

class ManualAttendanceTypeTest extends TestCase
{
    public function test_employee_helper_reflects_allow_manual_attendance_type(): void
    {
        $regular = new Employee(['allow_manual_attendance_type' => false]);
        $manual  = new Employee(['allow_manual_attendance_type' => true]);
        $default = new Employee();

        $this->assertFalse($regular->requiresManualAttendanceType());
        $this->assertTrue($manual->requiresManualAttendanceType());
        $this->assertFalse($default->requiresManualAttendanceType());
    }

    public function test_type_required_exception_logging_behavior(): void
    {
        $nearShiftEnd = new TypeRequiredException();
        $manualSelect = TypeRequiredException::forManualSelection();

        $this->assertTrue($nearShiftEnd->shouldLogRejection());
        $this->assertFalse($manualSelect->shouldLogRejection());
        $this->assertSame(__('notifications.please_select_attendance_type'), $manualSelect->getMessage());
    }

    public function test_rule_skips_regular_employee(): void
    {
        $rule    = $this->makeRule();
        $context = $this->makeContext(allowManual: false, hasShiftInfo: true);

        $rule->validate($context, requestType: null);

        $this->assertTrue(true);
    }

    public function test_rule_throws_for_manual_employee_with_active_shift_and_no_type(): void
    {
        $rule    = $this->makeRule();
        $context = $this->makeContext(allowManual: true, hasShiftInfo: true);

        foreach ([null, ''] as $emptyType) {
            try {
                $rule->validate($context, requestType: $emptyType);
                $this->fail('Expected TypeRequiredException was not thrown.');
            } catch (TypeRequiredException $e) {
                $this->assertFalse($e->shouldLogRejection());
                $this->assertSame(__('notifications.please_select_attendance_type'), $e->getMessage());
            }
        }
    }

    public function test_rule_passes_when_type_is_explicitly_provided(): void
    {
        $rule    = $this->makeRule();
        $context = $this->makeContext(allowManual: true, hasShiftInfo: true);

        $rule->validate($context, requestType: 'checkin');
        $rule->validate($context, requestType: 'checkout');

        $this->assertTrue(true);
    }

    public function test_rule_skips_hr_approved_requests(): void
    {
        $rule    = $this->makeRule();
        $context = $this->makeContext(allowManual: true, hasShiftInfo: true, isRequest: true);

        $rule->validate($context, requestType: null);

        $this->assertTrue(true);
    }

    public function test_rule_skips_when_outside_shift_window_and_employee_has_shift_today(): void
    {
        $rule    = $this->makeRule(hasShiftOnDate: true, noShiftAllowed: true);
        $context = $this->makeContext(allowManual: true, hasShiftInfo: false);

        $rule->validate($context, requestType: null);

        $this->assertTrue(true);
    }

    public function test_rule_skips_when_no_shift_and_no_shift_setting_disabled(): void
    {
        $rule    = $this->makeRule(hasShiftOnDate: false, noShiftAllowed: false);
        $context = $this->makeContext(allowManual: true, hasShiftInfo: false);

        $rule->validate($context, requestType: null);

        $this->assertTrue(true);
    }

    public function test_rule_throws_when_no_shift_and_no_shift_setting_enabled(): void
    {
        $rule    = $this->makeRule(hasShiftOnDate: false, noShiftAllowed: true);
        $context = $this->makeContext(allowManual: true, hasShiftInfo: false);

        $this->expectException(TypeRequiredException::class);
        $rule->validate($context, requestType: null);
    }

    public function test_attendance_service_does_not_dispatch_rejection_for_manual_type_selection(): void
    {
        Event::fake([AttendanceRejected::class]);

        $employee = new Employee(['allow_manual_attendance_type' => true]);
        $employee->id = 999;

        $resolveEmployee = Mockery::mock(ResolveEmployeeAction::class);
        $resolveEmployee->shouldReceive('execute')->once()->andReturn($employee);

        $validator = Mockery::mock(AttendanceValidator::class);
        $validator->shouldReceive('validate')->once()->andThrow(TypeRequiredException::forManualSelection());

        $handler = Mockery::mock(AttendanceHandler::class);
        $handler->shouldNotReceive('handle');

        $config = Mockery::mock(AttendanceConfig::class);
        $config->shouldReceive('getLockTimeout')->andReturn(5);
        $config->shouldReceive('getLockWaitTime')->andReturn(5);

        $service = new AttendanceService($resolveEmployee, $validator, $handler, $config);
        $result  = $service->handle(['employee_id' => 999, 'date_time' => '2026-12-14 09:00:00']);

        $this->assertFalse($result->success);
        $this->assertTrue($result->typeRequired);
        $this->assertSame(__('notifications.please_select_attendance_type'), $result->message);
        Event::assertNotDispatched(AttendanceRejected::class);
    }

    public function test_attendance_service_still_dispatches_rejection_for_near_shift_end_type_required(): void
    {
        Event::fake([AttendanceRejected::class]);

        $employee = new Employee(['allow_manual_attendance_type' => false]);
        $employee->id = 998;

        $resolveEmployee = Mockery::mock(ResolveEmployeeAction::class);
        $resolveEmployee->shouldReceive('execute')->once()->andReturn($employee);

        $validator = Mockery::mock(AttendanceValidator::class);
        $validator->shouldReceive('validate')->once()->andThrow(new TypeRequiredException());

        $handler = Mockery::mock(AttendanceHandler::class);
        $handler->shouldNotReceive('handle');

        $config = Mockery::mock(AttendanceConfig::class);
        $config->shouldReceive('getLockTimeout')->andReturn(5);
        $config->shouldReceive('getLockWaitTime')->andReturn(5);

        $service = new AttendanceService($resolveEmployee, $validator, $handler, $config);
        $result  = $service->handle(['employee_id' => 998, 'date_time' => '2026-12-14 15:45:00']);

        $this->assertFalse($result->success);
        $this->assertTrue($result->typeRequired);
        Event::assertDispatched(AttendanceRejected::class);
    }

    private function makeRule(bool $hasShiftOnDate = false, bool $noShiftAllowed = false): ManualAttendanceTypeRule
    {
        $shiftResolver = Mockery::mock(ShiftResolverInterface::class);
        $shiftResolver->shouldReceive('hasShiftOnDate')->andReturn($hasShiftOnDate);

        $config = Mockery::mock(AttendanceConfig::class);
        $config->shouldReceive('isNoShiftAttendanceAllowed')->andReturn($noShiftAllowed);

        return new ManualAttendanceTypeRule($shiftResolver, $config);
    }

    private function makeContext(
        bool $allowManual,
        bool $hasShiftInfo,
        bool $isRequest = false
    ): ValidationContext {
        $employee = new Employee(['allow_manual_attendance_type' => $allowManual]);
        $requestTime = Carbon::parse('2026-12-14 09:00:00');

        $shiftInfo = null;
        if ($hasShiftInfo) {
            $period = new WorkPeriod(['start_at' => '08:00:00', 'end_at' => '16:00:00']);
            $period->id = 1;
            $shiftInfo = new ShiftInfoDTO(
                period: $period,
                date: '2026-12-14',
                dayName: 'mon',
                start: Carbon::parse('2026-12-14 08:00:00'),
                end: Carbon::parse('2026-12-14 16:00:00'),
                windowStart: Carbon::parse('2026-12-14 06:00:00'),
                windowEnd: Carbon::parse('2026-12-14 18:00:00'),
            );
        }

        return new ValidationContext(
            employee: $employee,
            requestTime: $requestTime,
            shiftInfo: $shiftInfo,
            date: '2026-12-14',
            shiftRecords: collect(),
            dailyRecords: collect(),
            lastRecord: null,
            lastIsCheckIn: false,
            lastIsCheckOut: false,
            hasAnyCheckIn: false,
            hasAnyCheckOut: false,
            hasAnyDailyCheckIn: false,
            hasAnyDailyCheckOut: false,
            skipDuplicateTimestampCheck: false,
            isRequest: $isRequest,
        );
    }
}
