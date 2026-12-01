<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Employee;
use App\Enums\HR\Payroll\SalaryAllocationRule;
use Illuminate\Database\Eloquent\Model;

class EmployeeBranchLog extends Model
{
    use HasFactory;

    // - [x] إنشاء الـ Enum الاحترافي `SalaryAllocationRule` (PROPORTIONAL, FIRST_BRANCH, LAST_BRANCH)
    // - [x] إضافة محرك توزيع الرواتب `getSalarySegments` في موديل `EmployeeBranchLog`
    // - [x] تحديث `PayrollSimulationService` لاستخدام المنطق الموحد ودعم الفترات المخصصة
    // - [x] تحديث `PayrollRunService` لدعم الموظفين المنتقلين وتعدد الفترات
    // - [x] التحقق واصلاح أخطاء الـ Type Hinting

    protected $table = 'hr_employee_branch_logs';
    protected $fillable = ['employee_id', 'branch_id', 'start_at', 'end_at', 'created_by'];

    protected $casts = [
        'start_at' => 'datetime',
        'end_at'   => 'datetime',
    ];

    // Define the relationship with the Employee model
    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    // Define the relationship with the Branch model
    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Get the previous branch this employee was assigned to before this log entry.
     */
    public function getPreviousBranchAttribute(): ?Branch
    {
        $previousLog = static::where('employee_id', $this->employee_id)
            ->where(function ($q) {
                $q->where('start_at', '<', $this->start_at)
                    ->orWhere(function ($sub) {
                        $sub->where('start_at', '=', $this->start_at)
                            ->where('id', '<', $this->id);
                    });
            })
            ->orderByDesc('start_at')
            ->orderByDesc('id')
            ->first();

        return $previousLog?->branch;
    }

    /**
     * Check if this assignment is currently active.
     */
    public function getIsActiveAttribute(): bool
    {
        return is_null($this->end_at) || Carbon::parse($this->end_at)->isFuture();
    }

    /**
     * Scope for branch managers.
     */
    public function scopeForBranchManager(\Illuminate\Database\Eloquent\Builder $query, string $branchColumn = 'branch_id'): \Illuminate\Database\Eloquent\Builder
    {
        if (auth()->check() && (isSuperAdmin() || isSystemManager() || isHR())) {
            return $query;
        }

        if (auth()->check() && isBranchManager()) {
            $userBranchId = auth()->user()->branch_id;
            return $query->where(function ($q) use ($userBranchId, $branchColumn) {
                $q->where($branchColumn, $userBranchId)
                    ->orWhereHas('employee', function ($eq) use ($userBranchId) {
                        $eq->where('branch_id', $userBranchId);
                    });
            });
        }

        return $query;
    }

    /**
     * Scope to filter only employees with multiple branch assignments (transfers).
     */
    public function scopeTransferredEmployees(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->whereIn('employee_id', function ($sub) {
            $sub->select('employee_id')
                ->from('hr_employee_branch_logs')
                ->groupBy('employee_id')
                ->havingRaw('count(*) > 1');
        });
    }

    /**
     * Scope for active logs.
     */
    public function scopeActive(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where(function ($q) {
            $q->whereNull('end_at')
                ->orWhere('end_at', '>=', now()->toDateString());
        });
    }

    /**
     * Scope for past/ended logs.
     */
    public function scopePast(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->whereNotNull('end_at')
            ->where('end_at', '<', now()->toDateString());
    }

    // ─────────────────────────────────────────────────────────────
    // Helpers for Payroll Branch Transfer
    // ─────────────────────────────────────────────────────────────

    /**
     * جلب سجلات الفرع الفعّالة للموظف التي تتقاطع مع فترة الراتب.
     */
    public static function getForPeriod(int $employeeId, Carbon $periodStart, Carbon $periodEnd): EloquentCollection
    {
        return static::where('employee_id', $employeeId)
            ->where('start_at', '<=', $periodEnd)
            ->where(function ($q) use ($periodStart) {
                $q->whereNull('end_at')
                  ->orWhere('end_at', '>=', $periodStart);
            })
            ->orderBy('start_at')
            ->get();
    }

    /**
     * جلب آخر سجل فرع للموظف خلال فترة زمنية محددة (الشهر).
     */
    public static function getLastBranchLogForPeriod(int $employeeId, Carbon $periodStart, Carbon $periodEnd): ?self
    {
        return static::with('branch')
            ->where('employee_id', $employeeId)
            ->where('start_at', '<=', $periodEnd->copy()->endOfDay()->toDateTimeString())
            ->where(function ($q) use ($periodStart) {
                $q->whereNull('end_at')
                    ->orWhere('end_at', '>=', $periodStart->copy()->startOfDay()->toDateString());
            })
            ->orderByDesc('start_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * جلب آخر فرع كان الموظف مسجلاً به خلال فترة زمنية محددة (الشهر).
     */
    public static function getLastBranchForPeriod(int $employeeId, Carbon $periodStart, Carbon $periodEnd): ?Branch
    {
        return static::getLastBranchLogForPeriod($employeeId, $periodStart, $periodEnd)?->branch;
    }

    /**
     * جلب قائمة الفروع التي ارتبط بها الموظف خلال فترة زمنية محددة.
     *
     * @return Collection<int, Branch>
     */
    public static function getBranchesForPeriod(int $employeeId, Carbon $periodStart, Carbon $periodEnd): Collection
    {
        return static::with('branch')
            ->where('employee_id', $employeeId)
            ->where('start_at', '<=', $periodEnd->toDateTimeString())
            ->where(function ($q) use ($periodStart) {
                $q->whereNull('end_at')
                    ->orWhere('end_at', '>=', $periodStart->toDateTimeString());
            })
            ->orderBy('start_at')
            ->get()
            ->pluck('branch')
            ->filter()
            ->unique('id')
            ->values();
    }

    /**
     * جلب اسم آخر فرع كان الموظف مسجلاً به خلال فترة زمنية محددة (الشهر).
     */
    public static function getBranchNameForPeriod(int $employeeId, Carbon $periodStart, Carbon $periodEnd): ?string
    {
        return static::getLastBranchForPeriod($employeeId, $periodStart, $periodEnd)?->name;
    }

    /**
     * حساب عدد الأيام المتقاطعة بين هذا السجل وفترة الراتب.
     */
    public function daysOverlapWith(Carbon $periodStart, Carbon $periodEnd): int
    {
        $from = Carbon::parse($this->start_at)->max($periodStart);
        $to   = Carbon::parse($this->end_at ?? $periodEnd)->min($periodEnd);

        return max(0, (int) $from->diffInDays($to) + 1);
    }

    /**
     * جلب قائمة معرّفات الموظفين (employee_ids) الذين كانوا ينتمون لهذا الفرع في هذه الفترة.
     */
    public static function getEmployeesForBranchInRange(int $branchId, Carbon $startDate, Carbon $endDate): array
    {
        return static::where('branch_id', $branchId)
            ->where('start_at', '<=', $endDate->toDateString())
            ->where(function ($q) use ($startDate) {
                $q->whereNull('end_at')
                  ->orWhere('end_at', '>=', $startDate->toDateString());
            })
            ->distinct()
            ->pluck('employee_id')
            ->toArray();
    }

    /**
     * جلب فترة البداية والنهاية الفعلية للموظف داخل فرع معين خلال فترة زمنية محددة.
     */
    public static function getAssignmentRange(int $employeeId, int $branchId, Carbon $periodStart, Carbon $periodEnd): ?array
    {
        $log = static::where('employee_id', $employeeId)
            ->where('branch_id', $branchId)
            ->where('start_at', '<=', $periodEnd->toDateString())
            ->where(function ($q) use ($periodStart) {
                $q->whereNull('end_at')
                  ->orWhere('end_at', '>=', $periodStart->toDateString());
            })
            ->first();

        if (!$log) {
            return null;
        }

        return [
            'start' => Carbon::parse($log->start_at)->max($periodStart),
            'end'   => Carbon::parse($log->end_at ?? $periodEnd)->min($periodEnd),
        ];
    }

    /**
     * محرك توزيع الرواتب (Salary Allocation Engine):
     * يحدد فترات الاستحقاق للفرع بناءً على القاعدة المختارة.
     */
    public static function getSalarySegments(
        Employee $employee,
        Carbon $periodStart,
        Carbon $periodEnd,
        ?int $targetBranchId = null,
        ?SalaryAllocationRule $rule = null
    ): Collection {
        $rule = $rule ?? $employee->getEffectiveSalaryAllocationRule();

        // 1. جلب كل السجلات التي تتقاطع مع فترة الراتب
        $logs = static::where('employee_id', $employee->id)
            ->where('start_at', '<=', $periodEnd->toDateTimeString())
            ->where(function ($q) use ($periodStart) {
                $q->whereNull('end_at')
                    ->orWhere('end_at', '>=', $periodStart->toDateTimeString());
            })
            ->orderBy('start_at')
            ->get();

        if ($logs->isEmpty()) {
            return collect();
        }

        $segments = collect();

        switch ($rule) {
            case SalaryAllocationRule::PROPORTIONAL:
                foreach ($logs as $log) {
                    if ($targetBranchId && $log->branch_id != $targetBranchId) {
                        continue;
                    }

                    $segments->push([
                        'branch_id' => (int) $log->branch_id,
                        'start'     => Carbon::parse($log->start_at)->max($periodStart),
                        'end'       => Carbon::parse($log->end_at ?? $periodEnd)->min($periodEnd),
                    ]);
                }
                break;

            case SalaryAllocationRule::FIRST_BRANCH:
                $firstLog = $logs->first();
                if (is_null($targetBranchId) || $firstLog->branch_id == $targetBranchId) {
                    $segments->push([
                        'branch_id' => (int) $firstLog->branch_id,
                        'start'     => $periodStart->copy(),
                        'end'       => $periodEnd->copy(),
                    ]);
                }
                break;

            case SalaryAllocationRule::LAST_BRANCH:
                $lastLog = $logs->last();
                if (is_null($targetBranchId) || $lastLog->branch_id == $targetBranchId) {
                    $segments->push([
                        'branch_id' => (int) $lastLog->branch_id,
                        'start'     => $periodStart->copy(),
                        'end'       => $periodEnd->copy(),
                    ]);
                }
                break;
        }

        return $segments;
    }

    /**
     * Resolve the branch ID an employee belonged to on a given target date.
     * Uses EmployeePeriodHistory as a tie-breaker on exact transfer-boundary dates.
     */
    public static function resolveBranchIdAtDate(int $employeeId, Carbon|string $date): ?int
    {
        $parsedDate = $date instanceof Carbon ? $date->copy() : Carbon::parse($date);
        $dayStart = $parsedDate->copy()->startOfDay()->toDateTimeString();
        $dayEnd = $parsedDate->copy()->endOfDay()->toDateTimeString();

        $matchingLogs = static::query()
            ->where('employee_id', $employeeId)
            ->where('start_at', '<=', $dayEnd)
            ->where(function ($q) use ($dayStart) {
                $q->whereNull('end_at')
                    ->orWhere('end_at', '>=', $dayStart);
            })
            ->orderByDesc('start_at')
            ->orderByDesc('id')
            ->get(['id', 'branch_id', 'start_at', 'end_at']);

        if ($matchingLogs->isEmpty()) {
            return null;
        }

        if ($matchingLogs->count() === 1) {
            return (int) $matchingLogs->first()->branch_id;
        }

        // Tie-breaker for transfer day overlap: match historical shift branch if available
        $dateString = $parsedDate->toDateString();
        $candidateBranchIds = $matchingLogs->pluck('branch_id')->unique()->values()->all();

        $shiftBranchId = EmployeePeriodHistory::query()
            ->where('employee_id', $employeeId)
            ->where('active', true)
            ->where('start_date', '<=', $dateString)
            ->where(function ($q) use ($dateString) {
                $q->whereNull('end_date')
                    ->orWhere('end_date', '>=', $dateString);
            })
            ->whereIn('branch_id', $candidateBranchIds)
            ->orderByDesc('start_date')
            ->value('branch_id');

        if ($shiftBranchId) {
            return (int) $shiftBranchId;
        }

        return (int) $matchingLogs->first()->branch_id;
    }

    /**
     * Check whether an employee belonged to the given branch on a specific date.
     */
    public static function employeeBelongsToBranchAtDate(int $employeeId, int $branchId, Carbon|string $date): bool
    {
        $parsedDate = $date instanceof Carbon ? $date->copy() : Carbon::parse($date);
        $dayStart = $parsedDate->copy()->startOfDay()->toDateTimeString();
        $dayEnd = $parsedDate->copy()->endOfDay()->toDateTimeString();

        return static::query()
            ->where('employee_id', $employeeId)
            ->where('branch_id', $branchId)
            ->where('start_at', '<=', $dayEnd)
            ->where(function ($q) use ($dayStart) {
                $q->whereNull('end_at')
                    ->orWhere('end_at', '>=', $dayStart);
            })
            ->exists();
    }
}
