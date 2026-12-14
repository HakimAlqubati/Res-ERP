<?php

namespace App\Modules\HR\Attendance\Services;

use App\Models\Attendance;
use App\Modules\HR\Attendance\Actions\CreateMissedCheckoutRequestAction;
use App\Modules\HR\Attendance\Actions\DetermineCheckTypeAction;
use App\Modules\HR\Attendance\Contracts\AttendanceRepositoryInterface;
use App\Modules\HR\Attendance\Contracts\ShiftResolverInterface;
use App\Modules\HR\Attendance\DTOs\AttendanceContextDTO;
use App\Modules\HR\Attendance\DTOs\AttendanceResultDTO;
use App\Modules\HR\Attendance\Enums\CheckType;
use App\Modules\HR\Attendance\Events\CheckInRecorded;
use App\Modules\HR\Attendance\Events\CheckOutRecorded;
use App\Modules\HR\Attendance\Events\LateArrivalDetected;
use App\Modules\HR\Attendance\Exceptions\NoShiftFoundException;
use App\Modules\HR\Attendance\DTOs\ShiftInfoDTO;
use App\Modules\HR\Attendance\Enums\AttendanceType;

/**
 * معالج عمليات الحضور
 * 
 * يقوم بتنفيذ المنطق الأساسي لتسجيل الحضور:
 * 1. تحديد الوردية
 * 2. تحديد نوع العملية
 * 3. حساب التأخير/المغادرة
 * 4. حفظ السجل
 * 5. إطلاق الأحداث (تحديث المدد يتم عبر Listener)
 */
class AttendanceHandler
{
    public function __construct(
        private ShiftResolverInterface $shiftResolver,
        private DetermineCheckTypeAction $determineCheckType,
        private AttendanceCalculator $calculator,
        private AttendanceRepositoryInterface $repository,
        private CreateMissedCheckoutRequestAction $createMissedCheckoutRequest,
        private AttendanceConfig $config,
    ) {}

    /**
     * معالجة طلب الحضور
     */
    public function handle(AttendanceContextDTO $context): AttendanceResultDTO
    {
        // 1. تحديد الوردية (مع دعم إغلاق سجل الدخول المفتوح بدون وردية من اليوم السابق)
        $periodId = $context->payload['period_id'] ?? null;
        $this->resolveShiftOrNoShiftFallback($context, $periodId);

        // 2. تحديد نوع العملية (دخول/خروج)
        $context = $this->resolveCheckType($context, $periodId);

        // Check-out with no open check-in
        if ($context->isCheckOut() && !$context->lastCheckIn) {

            // إذا كان الطلب من نوع "request" (موافقة على طلب انصراف):
            // لا يمكن تسجيل خروج بدون دخول مسجّل مسبقاً — نُعيد failure DTO مباشرةً
            // (نفس نمط autoRequestCreated أدناه، بدون رمي exception)
            if ($context->attendanceType->value === AttendanceType::REQUEST->value) {
                return AttendanceResultDTO::failure(
                    __('notifications.cannot_checkout_without_checkin')
                );
            }

            // للحضور العادي (fingerprint/rfid/...): إنشاء طلب انصراف تلقائي لمراجعة HR.
            $this->createMissedCheckoutRequest->execute($context);

            return AttendanceResultDTO::autoRequestCreated(
                __('lang.auto_missed_checkout_request_created_success', ['default' => 'Auto-generated missed check-out request created. HR will review it shortly.'])
            );
        }

        // 3. حساب التأخير/المغادرة
        $context = $this->calculate($context);

        // 4. حفظ السجل
        $record = $this->persist($context);
        // 5. إطلاق الأحداث
        $this->dispatchEvents($record, $context);

        // 6. إرجاع النتيجة
        return AttendanceResultDTO::success(
            message: $this->getSuccessMessage($context->checkType),
            record: $record->fresh()
        );
    }

    /**
     * تحديد الوردية أو الرجوع لسجل دخول مفتوح بدون وردية عند عدم وجود وردية مطابقة
     */
    private function resolveShiftOrNoShiftFallback(AttendanceContextDTO $context, ?int $periodId): void
    {
        $shiftInfo = $this->shiftResolver->resolve(
            $context->employee,
            $context->requestTime,
            $this->repository,
            $periodId
        );

        // إذا تم تحديد فترة ولم يتم العثور عليها (غير مطابقة)
        if ($periodId && !$shiftInfo) {
            throw new \App\Modules\HR\Attendance\Exceptions\ShiftMismatchException();
        }

        if (!$shiftInfo) {
            $this->handleMissingShift($context);
            return;
        }

        $context->setShiftInfo($shiftInfo);

        if ($periodId === null) {
            $this->fallbackToSameDayOpenNoShiftIfNextDayShift($context);
        }
    }

    /**
     * معالجة حالة عدم مطابقة أي وردية (إغلاق دخول No Shift مفتوح أو السماح بدون وردية)
     */
    private function handleMissingShift(AttendanceContextDTO $context): void
    {
        $hasShiftToday = $this->shiftResolver->hasShiftOnDate($context->employee, clone $context->requestTime);

        if ($hasShiftToday || !$this->config->isNoShiftAttendanceAllowed()) {
            if ($this->tryAttachRecentOpenNoShiftCheckIn($context)) {
                return;
            }

            throw new NoShiftFoundException();
        }
        // الإعداد مفعّل والموظف بدون ورديات اليوم: نكمل بدون شيفت (period_id = null)
    }

    /**
     * تحديد نوع العملية (دخول/خروج) وربط سجل الدخول المفتوح
     */
    private function resolveCheckType(AttendanceContextDTO $context, ?int $periodId): AttendanceContextDTO
    {
        if ($context->checkType !== null) {
            return $context;
        }

        if ($context->getRequestedCheckType() && $context->workPeriod) {
            $context->setCheckType($context->getRequestedCheckType());

            if ($context->isCheckOut()) {
                $this->attachCheckInForExplicitCheckout($context, $periodId);
            }

            return $context;
        }

        return $this->determineCheckType->execute($context);
    }

    /**
     * البحث عن سجل الدخول المفتوح عند طلب انصراف صريح (الوردية الحالية ثم Fallback لـ No Shift)
     */
    private function attachCheckInForExplicitCheckout(AttendanceContextDTO $context, ?int $periodId): void
    {
        $lastCheckIn = $this->repository->findOpenCheckIn(
            $context->employee->id,
            $context->workPeriod->id,
            $context->shiftDate
        );

        if ($lastCheckIn) {
            $context->setLastCheckIn($lastCheckIn);
            return;
        }

        if ($periodId === null) {
            $this->tryAttachRecentOpenNoShiftCheckIn($context);
        }
    }

    /**
     * محاولة ربط السياق بسجل دخول مفتوح بدون وردية (اليوم أو اليوم السابق) لإغلاقه
     */
    private function tryAttachRecentOpenNoShiftCheckIn(AttendanceContextDTO $context): bool
    {
        if ($context->getRequestedCheckType() === CheckType::CHECKIN) {
            return false;
        }

        $openNoShiftCheckIn = $this->repository->findRecentOpenNoShiftCheckIn(
            $context->employee->id,
            $context->requestTime
        );

        if (!$openNoShiftCheckIn) {
            return false;
        }

        $context->attachOpenNoShiftCheckIn($openNoShiftCheckIn);

        return true;
    }

    /**
     * إذا التقط ShiftResolver شيفت اليوم التالي (عبر ساعات السماحية قبل البداية)
     * وكان لدى الموظف دخول No Shift مفتوح في نفس يوم الطلب، نغلق دخول اليوم الحالي أولاً
     */
    private function fallbackToSameDayOpenNoShiftIfNextDayShift(AttendanceContextDTO $context): void
    {
        if ($context->getRequestedCheckType() === CheckType::CHECKIN) {
            return;
        }

        $requestDate = $context->requestTime->toDateString();

        if (!$context->shiftDate || $context->shiftDate <= $requestDate) {
            return;
        }

        $hasOpenShiftCheckIn = $this->repository->findOpenCheckIn(
            $context->employee->id,
            $context->workPeriod->id,
            $context->shiftDate
        );

        if ($hasOpenShiftCheckIn) {
            return;
        }

        $sameDayOpenNoShift = $this->repository->findOpenNoShiftCheckIn(
            $context->employee->id,
            $requestDate
        );

        if ($sameDayOpenNoShift) {
            $context->attachOpenNoShiftCheckIn($sameDayOpenNoShift);
        }
    }


    /**
     * حساب التأخير أو المغادرة المبكرة
     */
    private function calculate(AttendanceContextDTO $context): AttendanceContextDTO
    {
        if ($context->isCheckIn()) {
            return $this->calculator->calculateCheckIn($context);
        }

        return $this->calculator->calculateCheckOut($context);
    }

    /**
     * حفظ سجل الحضور
     */
    private function persist(AttendanceContextDTO $context): Attendance
    {
        return $this->repository->create($context->toCreateArray());
    }

    /**
     * إطلاق الأحداث المناسبة
     */
    private function dispatchEvents(Attendance $record, AttendanceContextDTO $context): void
    {
        if ($context->isCheckIn()) {
            // إطلاق حدث تسجيل الدخول
            CheckInRecorded::dispatch(
                $record,
                $context->employee,
                $context->delayMinutes,
                $context->earlyArrivalMinutes,
                $context->status
            );

            // إطلاق حدث التأخير إذا وجد
            if ($context->delayMinutes > 0) {
                LateArrivalDetected::dispatch(
                    $record,
                    $context->employee,
                    $context->delayMinutes
                );
            }
        } else {
            // إطلاق حدث تسجيل الخروج
            CheckOutRecorded::dispatch(
                $record,
                $context->employee,
                $context->actualMinutes,
                $context->lateDepartureMinutes,
                $context->earlyDepartureMinutes,
                $context->status
            );
        }
    }

    /**
     * الحصول على رسالة النجاح
     */
    private function getSuccessMessage(CheckType $checkType): string
    {
        return $checkType->isCheckIn()
            ? __('notifications.check_in_success')
            : __('notifications.check_out_success');
    }
}
