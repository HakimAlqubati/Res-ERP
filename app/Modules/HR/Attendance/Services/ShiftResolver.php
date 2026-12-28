<?php

namespace App\Modules\HR\Attendance\Services;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\WorkPeriod;
use App\Modules\HR\Attendance\Contracts\AttendanceRepositoryInterface;
use App\Modules\HR\Attendance\Contracts\ShiftResolverInterface;
use App\Modules\HR\Attendance\DTOs\ShiftInfoDTO;
use App\Modules\HR\Attendance\Enums\CheckType;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * خدمة تحديد الوردية المناسبة
 * 
 * تحدد الوردية المناسبة للموظف بناءً على الوقت المطلوب
 * مع مراعاة الورديات الليلية والسماحيات
 */
class ShiftResolver implements ShiftResolverInterface
{
    private const MAX_OPEN_CHECKIN_HOURS = 24;

    public function __construct(
        private AttendanceConfig $config
    ) {}

    /**
     * تحديد الوردية المناسبة للموظف في وقت معين
     * 
     * @param Employee $employee الموظف
     * @param Carbon $time الوقت المطلوب
     * @param AttendanceRepositoryInterface|null $repository للتحقق من حالة الشيفتات (اختياري)
     * @return ShiftInfoDTO|null
     */
    public function resolve(
        Employee $employee,
        Carbon $time,
        ?AttendanceRepositoryInterface $repository = null,
        ?int $periodId = null
    ): ?ShiftInfoDTO {
        // 1. جلب جميع الورديات المحتملة حول هذا الوقت
        $candidates = $this->getCandidatePeriods($employee, $time);

        if ($candidates->isEmpty()) {
            return null;
        }
        // 2. جمع جميع الشيفتات التي يقع الوقت ضمن نافذتها
        $matchingShifts = $this->getAllMatchingShifts($candidates, $time);

        if ($matchingShifts->isEmpty()) {
            // Fallback: البحث عن بصمة دخول مفتوحة في ورديات الأيام القريبة
            if ($repository) {
                return $this->resolveFromOpenCheckIn($candidates, $employee, $repository, $time, $periodId);
            }
            return null;
        }

        // إذا تم تحديد شيفت معين، نبحث عنه
        if ($periodId) {
            $match = $matchingShifts->first(fn($m) => $m['candidate']['period']->id == $periodId);
            return $match ? $this->createShiftDTO($match) : null;
        }

        // 3. إذا كان هناك شيفت واحد فقط، نرجعه مباشرة
        if ($matchingShifts->count() === 1) {
            return $this->createShiftDTO($matchingShifts->first());
        }

        // 4. عند وجود عدة شيفتات متطابقة
        // إذا تم توفير repository، نستخدم الاختيار الذكي
        if ($repository) {
            return $this->selectBestShift($matchingShifts, $employee, $repository, $time);
        }

        // إذا لم يتم توفير repository، نرجع الأول (للتوافق العكسي)
        return $this->createShiftDTO($matchingShifts->first());
    }

    /**
     * جلب جميع الورديات المطابقة للنافذة الزمنية
     * 
     * @param Employee $employee الموظف
     * @param Carbon $time الوقت المطلوب
     * @return Collection قائمة الورديات المطابقة (كل عنصر يحتوي على candidate و bounds)
     */
    public function getMatchingShifts(Employee $employee, Carbon $time): Collection
    {
        $candidates = $this->getCandidatePeriods($employee, $time);

        if ($candidates->isEmpty()) {
            return collect();
        }

        return $this->getAllMatchingShifts($candidates, $time);
    }

    /**
     * جمع جميع الشيفتات التي يقع الوقت ضمن نافذتها
     */
    private function getAllMatchingShifts(Collection $candidates, Carbon $time): Collection
    {
        $matchingShifts = collect();

        foreach ($candidates as $candidate) {
            $bounds = $this->calculateBounds($candidate['period'], $candidate['date']);
            $windowStart = $bounds['windowStart'];
            $windowEnd = $bounds['windowEnd'];

            if ($time->betweenIncluded($windowStart, $windowEnd)) {
                $matchingShifts->push([
                    'candidate' => $candidate,
                    'bounds' => $bounds,
                ]);
            }
        }

        return $matchingShifts;
    }

    /**
     * Fallback: البحث عن بصمة دخول مفتوحة في الورديات المرشحة
     *
     * يُستخدم عندما لا يجد النظام أي وردية مطابقة للنافذة الزمنية،
     * لكن الموظف لديه بصمة دخول مفتوحة مؤهلة زمنياً في وردية قريبة
     */
    private function resolveFromOpenCheckIn(
        Collection $candidates,
        Employee $employee,
        AttendanceRepositoryInterface $repository,
        Carbon $time,
        ?int $periodId = null
    ): ?ShiftInfoDTO {
        $candidatesWithBounds = $this->attachBoundsToCandidates($candidates);
        $eligibleOpenCheckIns = $this->collectEligibleOpenCheckIns(
            $candidatesWithBounds,
            $employee,
            $repository,
            $time,
            $periodId
        );

        if ($eligibleOpenCheckIns->isEmpty()) {
            return null;
        }

        $latest = $eligibleOpenCheckIns
            ->sort(fn(array $a, array $b) => $this->compareOpenCheckIns($a, $b))
            ->first();

        return $this->createShiftDTO([
            'candidate' => $latest['candidate'],
            'bounds' => $latest['bounds'],
        ]);
    }

    /**
     * إرفاق الحدود الزمنية لكل وردية مرشحة
     */
    private function attachBoundsToCandidates(Collection $candidates): Collection
    {
        return $candidates->map(fn(array $candidate) => [
            'candidate' => $candidate,
            'bounds' => $this->calculateBounds($candidate['period'], $candidate['date']),
        ]);
    }

    /**
     * جمع جميع البصمات المفتوحة المؤهلة زمنياً من الورديات المرشحة
     */
    private function collectEligibleOpenCheckIns(
        Collection $candidatesWithBounds,
        Employee $employee,
        AttendanceRepositoryInterface $repository,
        Carbon $time,
        ?int $periodId = null
    ): Collection {
        $eligible = collect();
        $checkedKeys = [];

        foreach ($candidatesWithBounds as $item) {
            $candidate = $item['candidate'];
            $period = $candidate['period'];
            $date = $candidate['date'];

            if ($periodId !== null && (int) $period->id !== $periodId) {
                continue;
            }

            $key = "{$period->id}_{$date}";
            if (isset($checkedKeys[$key])) {
                continue;
            }
            $checkedKeys[$key] = true;

            $openCheckIn = $repository->findOpenCheckIn($employee->id, $period->id, $date);

            if (!$openCheckIn) {
                continue;
            }

            $checkInTime = $this->resolveCheckInTime($openCheckIn, $date, $item['bounds']);

            if (!$this->isEligibleOpenCheckIn($period, $checkInTime, $item['bounds'], $candidatesWithBounds, $time)) {
                continue;
            }

            $eligible->push([
                'candidate' => $candidate,
                'bounds' => $item['bounds'],
                'checkIn' => $openCheckIn,
                'checkInTime' => $checkInTime,
            ]);
        }

        return $eligible;
    }

    /**
     * استخراج الوقت الفعلي لبصمة الدخول المفتوحة
     */
    private function resolveCheckInTime(Attendance $openCheckIn, string $fallbackDate, array $bounds): Carbon
    {
        $hasRealDate = !empty($openCheckIn->real_check_date);
        $dateValue = $hasRealDate
            ? $openCheckIn->real_check_date
            : ($openCheckIn->check_date ?: $fallbackDate);

        $dateString = $dateValue instanceof \DateTimeInterface
            ? $dateValue->format('Y-m-d')
            : Carbon::parse((string) $dateValue)->toDateString();
        $timeString = $openCheckIn->check_time ?: '00:00:00';

        $parsed = Carbon::parse("{$dateString} {$timeString}");

        // معالجة احتياطية للورديات العابرة لمنتصف الليل في حال غياب real_check_date
        if (!$hasRealDate) {
            if (
                $parsed->lt($bounds['windowStart'])
                && $parsed->copy()->addDay()->betweenIncluded($bounds['windowStart'], $bounds['windowEnd'])
            ) {
                $parsed->addDay();
            } elseif (
                $parsed->gt($bounds['windowEnd'])
                && $parsed->copy()->subDay()->betweenIncluded($bounds['windowStart'], $bounds['windowEnd'])
            ) {
                $parsed->subDay();
            }
        }

        return $parsed;
    }

    /**
     * التحقق من الأهلية الزمنية لبصمة الدخول المفتوحة
     */
    private function isEligibleOpenCheckIn(
        WorkPeriod $period,
        Carbon $checkInTime,
        array $bounds,
        Collection $candidatesWithBounds,
        Carbon $time
    ): bool {
        // 1. استبعاد البصمات المستقبلية (وقتها الفعلي بعد وقت البصمة الحالية)
        if ($checkInTime->gt($time)) {
            return false;
        }

        // 2. قيود الحماية تطبق فقط على الورديات التي تبدأ وتنتهي في نفس اليوم
        // لضمان عدم التأثير على الورديات الليلية أو أي نوع وردية آخر
        if (!$this->isSameDayShift($period, $bounds)) {
            return true;
        }

        // استبعاد البصمات التي تجاوزت الحد المنطقي (24 ساعة)
        if ($time->gt($checkInTime->copy()->addHours(self::MAX_OPEN_CHECKIN_HOURS))) {
            return false;
        }

        // استبعاد البصمات التي بدأت بعدها دورة جديدة لنفس الوردية
        if ($this->hasSubsequentSameShiftStarted((int) $period->id, $bounds, $candidatesWithBounds, $time)) {
            return false;
        }

        return true;
    }

    /**
     * التحقق مما إذا كانت الوردية تبدأ وتنتهي في نفس اليوم
     */
    private function isSameDayShift(WorkPeriod $period, array $bounds): bool
    {
        return !$period->day_and_night && $bounds['start']->isSameDay($bounds['end']);
    }

    /**
     * التحقق مما إذا كانت هناك دورة تالية لنفس الوردية قد بدأت بالفعل قبل أو عند وقت البصمة
     */
    private function hasSubsequentSameShiftStarted(
        int $periodId,
        array $currentBounds,
        Collection $candidatesWithBounds,
        Carbon $time
    ): bool {
        return $candidatesWithBounds->contains(function (array $other) use ($periodId, $currentBounds, $time) {
            if ((int) $other['candidate']['period']->id !== $periodId) {
                return false;
            }

            $otherStart = $other['bounds']['start'];

            return $otherStart->gt($currentBounds['start'])
                && $otherStart->gte($currentBounds['end'])
                && $otherStart->lte($time);
        });
    }

    /**
     * مقارنة بصمتين مفتوحتين لاختيار الأحدث زمنياً
     */
    private function compareOpenCheckIns(array $a, array $b): int
    {
        $timeComparison = $b['checkInTime']->getTimestamp() <=> $a['checkInTime']->getTimestamp();

        if ($timeComparison !== 0) {
            return $timeComparison;
        }

        return ($b['checkIn']->id ?? 0) <=> ($a['checkIn']->id ?? 0);
    }

    /**
     * اختيار أفضل شيفت عند التعارض (الأولوية للشيفتات غير المكتملة)
     */
    private function selectBestShift(
        Collection $matchingShifts,
        Employee $employee,
        AttendanceRepositoryInterface $repository,
        Carbon $requestTime
    ): ?ShiftInfoDTO {

        // تقييم كل شيفت بناءً على حالة الاكتمال
        $scored = $matchingShifts->map(function ($match) use ($employee, $repository, $requestTime) {
            $candidate = $match['candidate'];
            $bounds = $match['bounds'];
            $date = $candidate['date'];
            $periodId = $candidate['period']->id;
            $shiftEnd = $bounds['end'];

            // جلب سجلات هذا الشيفت المحدد
            $records = $repository->getDailyRecords($employee->id, $date)
                ->where('period_id', $periodId);

            // الحصول على آخر سجل
            $lastRecord = $records->sortByDesc('id')->first();
            // تحديد النقاط بناءً على منطق بسيط وذكي
            $score = $this->calculateShiftScore($lastRecord, $shiftEnd, $requestTime);

            return [
                'match' => $match,
                'score' => $score,
                'lastRecord' => $lastRecord,
            ];
        });

        // اختيار الشيفت بأقل نقاط (أعلى أولوية)
        // عند تساوي النقاط، نفضل الشيفت الذي يحتوي على آخر نشاط (ID أكبر)
        // اختيار الشيفت بأقل نقاط (أعلى أولوية)
        // عند تساوي النقاط، نفضل الشيفت الذي يحتوي على آخر نشاط (ID أكبر)
        $best = $scored->sort(fn($a, $b) => $this->compareShiftScores($a, $b))->first();

        return $this->createShiftDTO($best['match']);
    }

    /**
     * دالة المقارنة لترتيب الشيفتات حسب الأفضلية
     */
    private function compareShiftScores(array $a, array $b): int
    {
        if ($a['score'] !== $b['score']) {
            return $a['score'] <=> $b['score'];
        }

        // إذا تساوت النقاط، نأخذ صاح آخر نشاط (الأحدث)
        $idA = $a['lastRecord']?->id ?? 0;
        $idB = $b['lastRecord']?->id ?? 0;

        return $idB <=> $idA; // ترتيب تنازلي حسب الـ ID
    }

    /**
     * حساب النقاط للشيفت بناءً على منطق بسيط
     * 
     * المنطق:
     * - آخر سجل check-in = جاري (0) - الأولوية الأولى
     * - لا توجد سجلات + الوردية لم تنته = جديد (1)
     * - لا توجد سجلات + الوردية انتهت = متأخر جداً (500)
     * - آخر سجل check-out + انتهى وقت الشيفت = مقفل (1000)
     */
    private function calculateShiftScore($lastRecord, Carbon $shiftEnd, Carbon $requestTime): int
    {
        // لا توجد سجلات
        if (!$lastRecord) {
            // التحقق: هل انتهت الوردية؟
            if ($requestTime->gte($shiftEnd)) {
                // الوقت الحالي بعد أو عند نهاية الشيفت = متأخر جداً
                return 500;
            }
            // الوردية لم تنته بعد = جديد
            return 1;
        }

        // آخر سجل هو check-in = جاري (الأولوية الأولى)
        if ($lastRecord->check_type === CheckType::CHECKIN->value) {
            return 0;
        }

        // آخر سجل هو check-out
        // نتحقق: هل انتهى وقت الشيفت؟
        if ($requestTime->gt($shiftEnd)) {
            // الوقت الحالي بعد نهاية الشيفت = مقفل
            return 1000;
        }

        // الوقت ما زال قبل أو عند نهاية الشيفت = يمكن العودة
        return 1;
    }

    /**
     * إنشاء ShiftInfoDTO من بيانات الشيفت
     */
    private function createShiftDTO(array $match): ShiftInfoDTO
    {
        $candidate = $match['candidate'];
        $bounds = $match['bounds'];

        return new ShiftInfoDTO(
            period: $candidate['period'],
            date: $candidate['date'],
            dayName: $candidate['day'],
            start: $bounds['start'],
            end: $bounds['end'],
            windowStart: $bounds['windowStart'],
            windowEnd: $bounds['windowEnd'],
        );
    }

    private function getCandidatePeriods(Employee $employee, Carbon $refTime): Collection
    {
        // نبحث في ثلاثة أيام: أمس، اليوم، غداً
        // لتغطية الورديات الليلية
        $dates = [
            $refTime->copy()->subDay()->toDateString(),
            $refTime->toDateString(),
            $refTime->copy()->addDay()->toDateString(),
        ];

        $candidates = collect();

        // تحميل الورديات مسبقاً لتجنب N+1
        $employee->loadMissing(['employeePeriods.workPeriod', 'employeePeriods.days', 'periodHistories.workPeriod']);

        foreach ($dates as $date) {
            $dayName = strtolower(Carbon::parse($date)->format('D'));

            // 1. فحص الشيفتات الحالية
            foreach ($employee->employeePeriods as $ep) {
                // التحقق من نطاق التاريخ
                if (!$this->isWithinDateRange($ep, $date)) {
                    continue;
                }

                // التحقق من يوم الأسبوع
                if (!$this->isWorkingDay($ep, $dayName)) {
                    continue;
                }

                if ($ep->workPeriod) {
                    // التحقق من أن الوردية نشطة (ليست disabled)
                    if (!$ep->workPeriod->active) {
                        continue;
                    }

                    $candidates->push([
                        'period' => $ep->workPeriod,
                        'date' => $date,
                        'day' => $dayName,
                    ]);
                }
            }

            // 2. فحص الشيفتات التاريخية (في حال كان هذا طلب لتاريخ قديم تغير فيه الشيفت)
            foreach ($employee->periodHistories as $ph) {
                // التحقق من نطاق التاريخ
                if (!$this->isWithinHistoricalDateRange($ph, $date)) {
                    continue;
                }

                // التحقق من الأيام
                if (!$this->isWorkingDayHistorical($ph, $dayName)) {
                    continue;
                }

                if ($ph->workPeriod) {
                    // التحقق من أن السجل التاريخي نشط
                    if (!$ph->active) {
                        continue;
                    }

                    $candidates->push([
                        'period' => $ph->workPeriod,
                        'date' => $date,
                        'day' => $dayName,
                    ]);
                }
            }
        }

        return $candidates;
    }

    /**
     * التحقق مما إذا كان لدى الموظف أي وردية في هذا التاريخ
     */
    public function hasShiftOnDate(Employee $employee, Carbon $date): bool
    {
        $dateString = $date->toDateString();
        $dayName = strtolower($date->format('D'));

        $employee->loadMissing(['employeePeriods.workPeriod', 'employeePeriods.days', 'periodHistories.workPeriod']);

        // 1. فحص الشيفتات الحالية
        foreach ($employee->employeePeriods as $ep) {
            if ($this->isWithinDateRange($ep, $dateString) && $this->isWorkingDay($ep, $dayName)) {
                if ($ep->workPeriod && $ep->workPeriod->active) {
                    return true;
                }
            }
        }

        // 2. فحص الشيفتات التاريخية
        foreach ($employee->periodHistories as $ph) {
            if ($this->isWithinHistoricalDateRange($ph, $dateString) && $this->isWorkingDayHistorical($ph, $dayName)) {
                if ($ph->workPeriod && $ph->active) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * التحقق من أن التاريخ ضمن نطاق الوردية التاريخية
     */
    private function isWithinHistoricalDateRange($periodHistory, string $date): bool
    {
        if ($periodHistory->start_date > $date) return false;
        if ($periodHistory->end_date && $periodHistory->end_date < $date) return false;
        return true;
    }

    /**
     * التحقق من أن اليوم هو يوم عمل في الوردية التاريخية
     */
    private function isWorkingDayHistorical($periodHistory, string $dayName): bool
    {
        if (!empty($periodHistory->period_days) && is_array($periodHistory->period_days)) {
            return in_array($dayName, $periodHistory->period_days);
        }

        if ($periodHistory->day_of_week) {
            return $periodHistory->day_of_week->value === $dayName;
        }

        return false;
    }

    /**
     * التحقق من أن التاريخ ضمن نطاق الوردية
     */
    private function isWithinDateRange($employeePeriod, string $date): bool
    {
        if ($employeePeriod->start_date > $date) {
            return false;
        }

        if ($employeePeriod->end_date && $employeePeriod->end_date < $date) {
            return false;
        }

        return true;
    }

    /**
     * التحقق من أن اليوم هو يوم عمل
     */
    private function isWorkingDay($employeePeriod, string $dayName): bool
    {
        return $employeePeriod->days->contains('day_of_week', $dayName);
    }

    /**
     * حساب حدود الوردية
     */
    public function calculateBounds(WorkPeriod $period, string $shiftDate): array
    {
        $startStr = $period->start_at;
        $endStr = $period->end_at;

        $shiftStart = Carbon::parse("$shiftDate $startStr");
        $shiftEnd = Carbon::parse("$shiftDate $endStr");

        // معالجة الوردية الليلية
        if ($period->day_and_night || $shiftEnd->lt($shiftStart)) {
            if ($shiftEnd->lt($shiftStart)) {
                $shiftEnd->addDay();
            }
        }

        $allowedBefore = $this->config->getAllowedHoursBefore();
        $allowedAfter = $this->config->getAllowedHoursAfter();

        return [
            'start' => $shiftStart,
            'end' => $shiftEnd,
            'windowStart' => $shiftStart->copy()->subHours($allowedBefore),
            'windowEnd' => $shiftEnd->copy()->addHours($allowedAfter),
        ];
    }
}
