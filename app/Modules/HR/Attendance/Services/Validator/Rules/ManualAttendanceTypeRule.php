<?php

namespace App\Modules\HR\Attendance\Services\Validator\Rules;

use App\Modules\HR\Attendance\Contracts\ShiftResolverInterface;
use App\Modules\HR\Attendance\Exceptions\TypeRequiredException;
use App\Modules\HR\Attendance\Services\AttendanceConfig;
use App\Modules\HR\Attendance\Services\Validator\ValidationContext;
use App\Modules\HR\Attendance\Services\Validator\ValidationRuleInterface;

/**
 * القاعدة 5.5: إلزام اختيار نوع العملية (دخول/خروج) يدوياً
 *
 * تُطبَّق فقط على الموظفين المفعّل لديهم خيار allow_manual_attendance_type
 * عندما لا يتم إرسال نوع العملية صراحةً في الطلب.
 */
class ManualAttendanceTypeRule implements ValidationRuleInterface
{
    public function __construct(
        private ShiftResolverInterface $shiftResolver,
        private AttendanceConfig $config
    ) {}

    public function validate(ValidationContext $context, ?string $requestType = null, ?int $periodId = null): void
    {
        if ($this->shouldSkip($context, $requestType)) {
            return;
        }

        if (!$this->isEligibleToAttendNow($context)) {
            return;
        }

        throw TypeRequiredException::forManualSelection();
    }

    /**
     * تخطي القاعدة إذا لم يكن الخيار مفعّلاً أو تم تحديد النوع مسبقاً أو كان طلباً معتمداً من HR
     */
    private function shouldSkip(ValidationContext $context, ?string $requestType): bool
    {
        return $context->isRequest
            || filled($requestType)
            || !$context->employee->requiresManualAttendanceType();
    }

    /**
     * التأكد من وجود وردية صالحة حالياً أو السماح بالحضور بدون وردية
     * حتى لا يُطلب من العامل اختيار النوع ثم يُرفض الطلب لاحقاً بسبب عدم وجود وردية
     */
    private function isEligibleToAttendNow(ValidationContext $context): bool
    {
        if ($context->shiftInfo !== null) {
            return true;
        }

        $hasShiftToday = $this->shiftResolver->hasShiftOnDate(
            $context->employee,
            $context->requestTime->copy()
        );

        return !$hasShiftToday && $this->config->isNoShiftAttendanceAllowed();
    }
}
