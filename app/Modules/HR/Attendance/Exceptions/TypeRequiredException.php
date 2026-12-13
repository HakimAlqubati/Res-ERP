<?php

namespace App\Modules\HR\Attendance\Exceptions;

/**
 * استثناء: يجب تحديد نوع العملية (دخول/خروج) صراحة
 * 
 * يحدث عند محاولة تسجيل حضور قرب نهاية الشيفت بدون سجلات سابقة
 */
class TypeRequiredException extends AttendanceException
{
    protected string $errorKey = 'type_required';

    public function __construct(
        ?string $message = null,
        private bool $logRejection = true
    ) {
        parent::__construct(
            $message ?? __('notifications.cannot_auto_checkin_near_shift_end')
        );
    }

    /**
     * مصنع خاص بطلب اختيار النوع اليدوي (لا يُسجّل كمحاولة مرفوضة في قاعدة البيانات)
     */
    public static function forManualSelection(): self
    {
        return new self(
            message: __('notifications.please_select_attendance_type'),
            logRejection: false
        );
    }

    /**
     * هل ينبغي تسجيل هذه الحالة كمحاولة حضور مرفوضة؟
     */
    public function shouldLogRejection(): bool
    {
        return $this->logRejection;
    }
}
