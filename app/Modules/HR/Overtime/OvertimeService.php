<?php

namespace App\Modules\HR\Overtime;

use App\Models\EmployeeOvertime;
use App\Models\Employee;
use Exception;
use Illuminate\Support\Facades\DB;

class OvertimeService
{
    /**
     * Handle overtime creation based on day
     *
     * @param array $data
     * @return bool
     * @throws Exception
     */
    public function handleOvertimeByDay(array $data): bool
    {
        DB::beginTransaction();
        try {
            $employees = $data['employees'];
            foreach ($employees as $index => $employee) {
                $hours = $employee['hours'];
                if (is_string($hours) && strpos($hours, ':') !== false) {
                    $hours = EmployeeOvertime::parseToDecimalHours($hours);
                }

                EmployeeOvertime::create([
                    'employee_id' => $employee['employee_id'],
                    'date'        => $data['date'],
                    'period_id'   => $employee['period_id'] ?? null,
                    'start_time'  => $employee['start_time'] ?? null,
                    'end_time'    => $employee['end_time'] ?? null,
                    'hours'       => $hours,
                    'notes'       => $employee['notes'] ?? null,
                    'branch_id'   => $data['branch_id'],
                    'created_by'  => auth()->id(),
                    'type'        => EmployeeOvertime::TYPE_BASED_ON_DAY,
                    'status'      => EmployeeOvertime::STATUS_PENDING,
                ]);
            }
            DB::commit();
            return true;
        } catch (Exception $th) {
            DB::rollBack();
            // We rethrow the exception so the controller can handle it (show notification etc)
            throw $th;
        }
    }

    /**
     * Handle overtime creation based on month
     *
     * @param array $data
     * @return bool
     * @throws Exception
     */
    public function handleOverTimeMonth(array $data): bool
    {
        DB::beginTransaction();
        try {
            $employees = $data['employees_with_month'];

            foreach ($employees as $index => $employee) {
                $attendancesDates = $employee['attendances_dates'];

                foreach ($attendancesDates as $value) {
                    $date       = $value['attendance_date'];
                    $totalHours = $value['total_hours'];
                    $hours      = $this->getTotalHours($totalHours);

                    EmployeeOvertime::create([
                        'employee_id' => $employee['employee_id'],
                        'date'        => $date,
                        // 'start_time' => $employee['start_time'],
                        // 'end_time' => $employee['end_time'],
                        'hours'       => $hours,
                        'notes'       => $employee['notes'],
                        'branch_id'   => $data['branch_id'],
                        'created_by'  => auth()->id(),
                        'type'        => EmployeeOvertime::TYPE_BASED_ON_MONTH,
                        'status'      => EmployeeOvertime::STATUS_PENDING,

                    ]);
                }
            }
            DB::commit();
            return true;
        } catch (Exception $th) {
            DB::rollBack();
            throw $th;
        }
    }

    /**
     * Store bulk overtime records after duplicate checking.
     *
     * @param array $data
     * @return array
     * @throws Exception
     */
    public function storeBulkOvertime(array $data): array
    {
        if ($data['type'] === EmployeeOvertime::TYPE_BASED_ON_DAY && ! empty($data['employees'])) {
            foreach ($data['employees'] as $idx => $empItem) {
                if (empty($empItem['period_id']) && ! empty($empItem['employee_id']) && ! empty($data['date'])) {
                    $data['employees'][$idx]['period_id'] = EmployeeOvertime::resolvePeriodId(
                        (int) $empItem['employee_id'],
                        (string) $data['date'],
                        $empItem['start_time'] ?? null
                    );
                }
            }

            // In-request deduplication by (employee_id + period_id)
            $data['employees'] = collect($data['employees'])
                ->unique(fn ($emp) => $emp['employee_id'] . '_' . ($emp['period_id'] ?? 'null'))
                ->values()
                ->all();
        } elseif (! empty($data['employees'])) {
            $data['employees'] = collect($data['employees'])
                ->unique('employee_id')
                ->values()
                ->all();
        }

        $employeeIds = collect($data['employees'])->pluck('employee_id')->unique()->values();

        $existingRecords = EmployeeOvertime::where('date', $data['date'])
            ->where('type', $data['type'])
            ->whereIn('employee_id', $employeeIds)
            ->with('employee:id,name')
            ->get();

        $skippedRecords = collect();

        if ($existingRecords->isNotEmpty()) {
            $noShiftValue = \App\Modules\HR\Attendance\Enums\AttendanceStatus::NO_SHIFT->value;
            $noShiftEmployeeIds = \App\Models\Attendance::query()
                ->whereIn('employee_id', $employeeIds)
                ->where('check_date', $data['date'])
                ->where('accepted', 1)
                ->whereNull('deleted_at')
                ->where(function ($q) use ($noShiftValue) {
                    $q->whereNull('period_id')
                        ->orWhere('status', $noShiftValue);
                })
                ->pluck('employee_id')
                ->unique()
                ->toArray();

            $filteredEmployees = [];

            foreach ($data['employees'] as $employee) {
                $empId = (int) $employee['employee_id'];
                $empExisting = $existingRecords->where('employee_id', $empId);

                if ($empExisting->isEmpty()) {
                    $filteredEmployees[] = $employee;
                    continue;
                }

                $isDuplicate = false;
                $matchedRecord = $empExisting->first();

                if ($data['type'] === EmployeeOvertime::TYPE_BASED_ON_MONTH) {
                    $isDuplicate = true;
                } else {
                    $empPeriodId = isset($employee['period_id']) && $employee['period_id'] !== null && $employee['period_id'] !== ''
                        ? (int) $employee['period_id']
                        : null;
                    $hasNoShift = in_array($empId, $noShiftEmployeeIds);

                    if ($empPeriodId !== null) {
                        $samePeriodRecord = $empExisting->first(fn ($r) => $r->period_id !== null && (int) $r->period_id === $empPeriodId);
                        $nullPeriodConflict = ! $hasNoShift ? $empExisting->first(fn ($r) => $r->period_id === null) : null;
                        if ($samePeriodRecord || $nullPeriodConflict) {
                            $isDuplicate = true;
                            $matchedRecord = $samePeriodRecord ?: $nullPeriodConflict;
                        }
                    } else {
                        if ($hasNoShift) {
                            $nullRecord = $empExisting->first(fn ($r) => $r->period_id === null);
                            if ($nullRecord) {
                                $isDuplicate = true;
                                $matchedRecord = $nullRecord;
                            }
                        } else {
                            $isDuplicate = true;
                        }
                    }
                }

                if ($isDuplicate) {
                    $skippedRecords->push($matchedRecord);
                } else {
                    $filteredEmployees[] = $employee;
                }
            }

            $data['employees'] = array_values($filteredEmployees);

            // Filter employees_with_month if it exists (for TYPE_BASED_ON_MONTH)
            if (isset($data['employees_with_month']) && $data['type'] === EmployeeOvertime::TYPE_BASED_ON_MONTH) {
                $existingEmployeeIds = $existingRecords->pluck('employee_id')->toArray();
                $data['employees_with_month'] = array_values(array_filter($data['employees_with_month'], function ($employee) use ($existingEmployeeIds) {
                    return ! in_array($employee['employee_id'], $existingEmployeeIds);
                }));
            }

            // If all were duplicates
            if (empty($data['employees'])) {
                $duplicateNames = $skippedRecords->unique('employee_id')->map(function ($record) {
                    return $record->employee
                        ? "{$record->employee->name} (#{$record->employee_id})"
                        : "#{$record->employee_id}";
                })->implode(', ');

                throw new Exception("Overtime already exists for: {$duplicateNames} on {$data['date']}");
            }
        }

        if ($data['type'] === EmployeeOvertime::TYPE_BASED_ON_DAY) {
            $this->handleOvertimeByDay($data);
        } elseif ($data['type'] === EmployeeOvertime::TYPE_BASED_ON_MONTH) {
            $this->handleOverTimeMonth($data);
        }

        $skippedCount = $skippedRecords->count();
        $message = $skippedCount > 0
            ? "Overtime records created successfully. Skipped {$skippedCount} existing records."
            : 'Overtime records created successfully';

        return [
            'status' => true,
            'message' => $message,
            'count' => count($data['employees'])
        ];
    }

    /**
     * Automatically process suggested overtime for a specific date and branch.
     *
     * @param string $date
     * @param int|null $branchId
     * @return array
     */
    public function autoProcessSuggestedOvertime(string $date, ?int $branchId = null): array
    {
        $branchQuery = \App\Models\Branch::query();
        if ($branchId) {
            $branchQuery->where('id', $branchId);
        } else {
            $branchQuery->where('active', 1);
        }

        $branches = $branchQuery->get();
        $results = [];

        foreach ($branches as $branch) {
            $suggestions = $this->getSuggestedOvertimeV3($date, $date, $branch->id);
            if (empty($suggestions) || !isset($suggestions[$date])) {
                $results[$branch->name] = 0;
                continue;
            }

            $employeesToStore = $suggestions[$date];

            try {
                $storeData = [
                    'type' => EmployeeOvertime::TYPE_BASED_ON_DAY,
                    'date' => $date,
                    'branch_id' => $branch->id,
                    'employees' => $employeesToStore
                ];

                $storeResult = $this->storeBulkOvertime($storeData);
                $results[$branch->name] = $storeResult['count'] ?? count($employeesToStore);
            } catch (Exception $e) {
                $results[$branch->name] = "Skipped/Error: " . $e->getMessage();
            }
        }

        return $results;
    }

    /**
     * Calculate total hours from time string
     *
     * @param string $timeString
     * @return float
     */
    public function getTotalHours($timeString)
    {
        // Extract hours and minutes using regular expressions
        preg_match('/(\d+)\s*h/', $timeString, $hoursMatch);
        preg_match('/(\d+)\s*m/', $timeString, $minutesMatch);

        $hours   = isset($hoursMatch[1]) ? (int) $hoursMatch[1] : 0;
        $minutes = isset($minutesMatch[1]) ? (int) $minutesMatch[1] : 0;

        // Convert minutes to hours and add to the total hours
        $totalHours = $hours + ($minutes / 60);

        return $totalHours;
    }

    /**
     * Approve overtime
     *
     * @param int $id
     * @return EmployeeOvertime
     * @throws Exception
     */
    /**
     * Approve overtime
     *
     * @param array|int $ids
     * @return \Illuminate\Database\Eloquent\Collection
     * @throws Exception
     */
    public function approve(array|int $ids)
    {
        $ids = is_array($ids) ? $ids : [$ids];

        return \DB::transaction(function () use ($ids) {
            try {
                $overtimes = EmployeeOvertime::whereIn('id', $ids)->get();

                foreach ($overtimes as $overtime) {
                    $overtime->update([
                        'status'      => EmployeeOvertime::STATUS_APPROVED,
                        'approved_by' => auth()->id(),
                        'approved_at' => now(),
                    ]);
                }

                return $overtimes;
            } catch (\Exception $e) {
                throw new \Exception($e->getMessage());
            }
        });
    }

    /**
     * Undo overtime approval
     *
     * @param array|int $ids
     * @return \Illuminate\Database\Eloquent\Collection
     * @throws Exception
     */
    public function undoApproval(array|int $ids)
    {
        $ids = is_array($ids) ? $ids : [$ids];

        return \DB::transaction(function () use ($ids) {
            try {
                $overtimes = EmployeeOvertime::whereIn('id', $ids)
                    ->where('status', EmployeeOvertime::STATUS_APPROVED)
                    ->get();
                if ($overtimes->isEmpty()) {
                    throw new \Exception("No approved overtime found.");
                }
                foreach ($overtimes as $overtime) {
                    $overtime->update([
                        'status'      => EmployeeOvertime::STATUS_PENDING,
                        'approved_by' => null,
                        'approved_at' => null,
                    ]);
                }

                return $overtimes;
            } catch (\Exception $e) {
                throw new \Exception($e->getMessage());
            }
        });
    }

    /**
     * Reject overtime
     *
     * @param array|int $ids
     * @return \Illuminate\Database\Eloquent\Collection
     * @throws Exception
     */
    public function reject(array|int $ids)
    {
        $ids = is_array($ids) ? $ids : [$ids];

        return \DB::transaction(function () use ($ids) {
            try {
                $overtimes = EmployeeOvertime::whereIn('id', $ids)
                    ->where('status', EmployeeOvertime::STATUS_PENDING)
                    ->get();
                if ($overtimes->isEmpty()) {
                    throw new \Exception("No pending overtime found.");
                }
                foreach ($overtimes as $overtime) {
                    $overtime->update([
                        'status'      => EmployeeOvertime::STATUS_REJECTED,
                        'rejected_by' => auth()->id(),
                        'rejected_at' => now(),
                    ]);
                }

                return $overtimes;
            } catch (\Exception $e) {
                throw new \Exception($e->getMessage());
            }
        });
    }

    /**
     * Update overtime hours for a specific record.
     *
     * @param int $id
     * @param float|int|string $hours
     * @return EmployeeOvertime
     * @throws Exception
     */
    public function updateHours(int $id, float|int|string $hours): EmployeeOvertime
    {
        $overtime = EmployeeOvertime::findOrFail($id);

        if ($overtime->status === EmployeeOvertime::STATUS_APPROVED) {
            throw new Exception('Cannot update an approved overtime record. Please undo the approval first.', 403);
        }

        if (is_string($hours) && strpos($hours, ':') !== false) {
            $hours = EmployeeOvertime::parseToDecimalHours($hours);
        }

        $overtime->update([
            'hours' => $hours,
        ]);

        return $overtime;
    }

    /**
     * Get overtime records
     *
     * @param array $filters
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator
     */
    public function getOvertime(array $filters = [])
    {
        $query = EmployeeOvertime::query()
            ->with(['employee:id,name', 'approvedBy:id,name', 'createdBy:id,name', 'rejectedBy:id,name']);

        if (isset($filters['employee_id'])) {
            $query->where('employee_id', $filters['employee_id']);
        }

        if (isset($filters['date_from'])) {
            $query->whereDate('date', '>=', $filters['date_from']);
        }

        if (isset($filters['date_to'])) {
            $query->whereDate('date', '<=', $filters['date_to']);
        }

        if (isset($filters['status'])) {
            if (in_array($filters['status'], EmployeeOvertime::STATUSES)) {
                $query->where('status', $filters['status']);
            }
        }

        if (isset($filters['branch_id'])) {
            $query->where('branch_id', $filters['branch_id']);
        }

        return $query->latest('id')->paginate($filters['per_page'] ?? 15)
        ->through(fn ($item) => $item->append('hours_formatted'));
        
    }

    /**
     * Get suggested overtime for employees in a branch for a specific date
     *
     * @param string $date
     * @param int $branchId
     * @return array
     */
    public function getSuggestedOvertime(string $date, int $branchId): array
    {
        $employees = Employee::where('branch_id', $branchId)
            // ->forBranchManager() // You might need to check if this scope is applicable or needs arguments in this context
            ->where('active', 1)
            ->get();

        $employeesWithOvertime = [];

        foreach ($employees as $employee) {
            // Calculate overtime for the specified date
            if (method_exists($employee, 'calculateEmployeeOvertime')) {
                $overtimeResults = $employee->calculateEmployeeOvertime($employee, $date);

                if (! empty($overtimeResults)) {
                    foreach ($overtimeResults as $result) {
                        $hoursFormatted = $result['overtime_formatted']
                            ?? (isset($result['supposed_duration_minutes'])
                                ? EmployeeOvertime::formatMinutes($result['supposed_duration_minutes'])
                                : EmployeeOvertime::formatHours($result['overtime_hours']));

                        $employeesWithOvertime[] = [
                            'employee_id'     => $employee->id,
                            'name'            => $employee->name,
                            'period_id'       => $result['period_id'] ?? null,
                            'period_name'     => $result['period_name'] ?? null,
                            'start_time'      => $result['overtime_start_time'],
                            'end_time'        => $result['overtime_end_time'],
                            'hours'           => $hoursFormatted,
                            'hours_formatted' => $hoursFormatted,
                            'notes'           => null,
                        ];
                    }
                }
            }
        }

        return $employeesWithOvertime;
    }

    /**
     * Get suggested overtime for employees in a branch for a date range (V2)
     * Groups the results by date.
     *
     * @param string $fromDate
     * @param string $toDate
     * @param int $branchId
     * @return array
     */
    public function getSuggestedOvertimeV2(string $fromDate, string $toDate, int $branchId): array
    {
        $employees = Employee::where('branch_id', $branchId)
            ->where('active', 1)
            ->get();

        $groupedOvertime = [];
        $startDate = \Carbon\Carbon::parse($fromDate);
        $endDate = \Carbon\Carbon::parse($toDate);

        // Iterate through each date in the range
        for ($date = $startDate; $date->lte($endDate); $date->addDay()) {
            $dateString = $date->toDateString();
            $dailyOvertime = [];

            foreach ($employees as $employee) {
                if (method_exists($employee, 'calculateEmployeeOvertime')) {
                    $overtimeResults = $employee->calculateEmployeeOvertime($employee, $dateString);

                    if (! empty($overtimeResults)) {
                        foreach ($overtimeResults as $result) {
                            $hoursFormatted = $result['overtime_formatted']
                                ?? (isset($result['supposed_duration_minutes'])
                                    ? EmployeeOvertime::formatMinutes($result['supposed_duration_minutes'])
                                    : EmployeeOvertime::formatHours($result['overtime_hours']));

                            $dailyOvertime[] = [
                                'employee_id'     => $employee->id,
                                'name'            => $employee->name,
                                'period_id'       => $result['period_id'] ?? null,
                                'period_name'     => $result['period_name'] ?? null,
                                'start_time'      => $result['overtime_start_time'],
                                'end_time'        => $result['overtime_end_time'],
                                'hours'           => $hoursFormatted,
                                'hours_formatted' => $hoursFormatted,
                                'notes'           => null,
                            ];
                        }
                    }
                }
            }

            if (!empty($dailyOvertime)) {
                $groupedOvertime[$dateString] = $dailyOvertime;
            }
        }

        return $groupedOvertime;
    }

    public function getSuggestedOvertimeV3(string $fromDate, string $toDate, int $branchId): array
    {
        // 1. جلب الإعدادات مرة واحدة فقط (O(1) Database hit)
        $allowedOffset = \App\Models\Attendance::getMinutesByConstant(\App\Models\Setting::getSetting('period_allowed_to_calculate_overtime'));
        $halfHourRule = \App\Models\Setting::getSetting('calculating_overtime_with_half_hour_after_hour') == 1;

        // 2. التحميل المسبق (Eager Loading) لكل البيانات المطلوبة بنطاق التواريخ
        $employees = Employee::where('branch_id', $branchId)
            ->where('active', 1) 
            ->with([

                'attendances' => function ($query) use ($fromDate, $toDate) {
                    $query->whereBetween('check_date', [$fromDate, $toDate])
                        ->where('accepted', 1)
                        ->orderBy('check_date')
                        ->orderBy('id'); // 👈 التعديل هنا: الترتيب بالـ ID وليس بالوقت
                },
                'periodHistories' => function ($query) use ($fromDate, $toDate) {
                    $query->where('active', 1)
                        ->where(function ($q) use ($toDate) {
                            $q->whereNull('start_date')->orWhere('start_date', '<=', $toDate);
                        })
                        ->where(function ($q) use ($fromDate) {
                            $q->whereNull('end_date')->orWhere('end_date', '>=', $fromDate);
                        })
                        ->with('workPeriod');
                },
                'overtimes' => function ($query) use ($fromDate, $toDate) {
                    $query->whereBetween('date', [$fromDate, $toDate])
                        ->where('status', EmployeeOvertime::STATUS_APPROVED);
                },
                'allDayOvertimes' => function ($query) use ($fromDate, $toDate) {
                    $query->whereBetween('date', [$fromDate, $toDate]);
                },
            ])
            ->get();
        $groupedOvertime = [];
        $periodDates = \Carbon\CarbonPeriod::create($fromDate, $toDate);

        // 3. المعالجة السريعة داخل الذاكرة (بدون أي استعلام قاعدة بيانات هنا)
        foreach ($periodDates as $dateObj) {
            $dateString = $dateObj->toDateString();
            $dailyOvertime = [];

            foreach ($employees as $employee) {
                // استدعاء دالة الحساب التي تعمل على الـ Collections المحملة مسبقاً
                $overtimeResults = $employee->calculateOvertimeInMemory($dateString, $allowedOffset, $halfHourRule);
                if (! empty($overtimeResults)) {
                    // دعم كلٍّ من مصفوفة الفترات أو المصفوفة المفردة للتوافقية
                    $items = isset($overtimeResults[0]) && is_array($overtimeResults[0])
                        ? $overtimeResults
                        : [$overtimeResults];

                    foreach ($items as $result) {
                        $hoursFormatted = $result['overtime_formatted']
                            ?? (isset($result['supposed_duration_minutes'])
                                ? EmployeeOvertime::formatMinutes($result['supposed_duration_minutes'])
                                : EmployeeOvertime::formatHours($result['overtime_hours']));

                        $dailyOvertime[] = [
                            'employee_id'     => $employee->id,
                            'name'            => $employee->name,
                            'period_id'       => $result['period_id'] ?? null,
                            'period_name'     => $result['period_name'] ?? null,
                            'start_time'      => $result['overtime_start_time'],
                            'end_time'        => $result['overtime_end_time'],
                            'hours'           => $hoursFormatted,
                            'hours_formatted' => $hoursFormatted,
                            'notes'           => null,
                        ];
                    }
                }
            }

            if (!empty($dailyOvertime)) {
                $groupedOvertime[$dateString] = $dailyOvertime;
            }
        }

        return $groupedOvertime;
    }

    /**
     * Format overtime hours to H:i format (e.g. 1:27)
     *
     * @param array $result
     * @return string
     */
    private function formatOvertimeHours(array $result): string
    {
        if (isset($result['supposed_duration_minutes'])) {
            $totalMinutes = (int) $result['supposed_duration_minutes'];
            $hours = intdiv($totalMinutes, 60);
            $minutes = $totalMinutes % 60;
            return sprintf('%d:%02d', $hours, $minutes);
        }

        $rawHours = (string) ($result['overtime_hours'] ?? 0);
        return str_replace('.', ':', $rawHours);
    }
}
