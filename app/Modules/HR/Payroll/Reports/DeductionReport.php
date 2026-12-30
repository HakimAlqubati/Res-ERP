<?php

declare(strict_types=1);

namespace App\Modules\HR\Payroll\Reports;

use App\Enums\HR\Payroll\SalaryTransactionType;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\SalaryTransaction;
use App\Modules\HR\Payroll\DTOs\DeductionReportFilterDTO;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class DeductionReport
{
    /**
     * Get the summary of deductions based on the provided filters.
     *
     * Employer contributions are company-borne costs and are excluded by default.
     * Even when explicitly included for visibility, they are tracked separately
     * and never summed into employee deduction totals.
     *
     * @param DeductionReportFilterDTO $filters
     * @return array
     */
    public function getSummary(DeductionReportFilterDTO $filters): array
    {
        $txTable = (new SalaryTransaction())->getTable();
        $empTable = (new Employee())->getTable();
        $branchTable = (new Branch())->getTable();
        $employerType = SalaryTransactionType::TYPE_EMPLOYER_CONTRIBUTION->value;

        $query = SalaryTransaction::query()
            ->toBase()
            ->join($empTable, "{$empTable}.id", '=', "{$txTable}.employee_id")
            ->leftJoin($branchTable, "{$branchTable}.id", '=', "{$empTable}.branch_id")
            ->whereNull("{$txTable}.deleted_at")
            ->where("{$txTable}.status", SalaryTransaction::STATUS_APPROVED)
            ->whereBetween("{$txTable}.date", [
                $filters->fromDate->copy()->startOfDay()->format('Y-m-d H:i:s'),
                $filters->toDate->copy()->endOfDay()->format('Y-m-d H:i:s'),
            ]);

        // Filter operations and types — explicitly exclude employer contributions from employee deductions
        if ($filters->includeEmployerContribution) {
            $query->where(function ($q) use ($txTable, $employerType) {
                $q->where(function ($sub) use ($txTable, $employerType) {
                    $sub->where("{$txTable}.operation", SalaryTransaction::OPERATION_SUB)
                        ->where("{$txTable}.type", '!=', $employerType);
                })->orWhere("{$txTable}.type", $employerType);
            });
        } else {
            $query->where("{$txTable}.operation", SalaryTransaction::OPERATION_SUB)
                ->where("{$txTable}.type", '!=', $employerType);
        }

        if ($filters->groupBy === DeductionReportFilterDTO::GROUP_BY_EMPLOYEE) {
            if ($filters->employeeId) {
                $query->where("{$txTable}.employee_id", $filters->employeeId);
            }
        } elseif ($filters->groupBy === DeductionReportFilterDTO::GROUP_BY_BRANCH) {
            if (!empty($filters->branchIds)) {
                $query->whereIn("{$empTable}.branch_id", $filters->branchIds);
            }
        }

        $rows = $query
            ->selectRaw(
                "{$txTable}.employee_id, " .
                "{$empTable}.name AS employee_name, " .
                "{$branchTable}.name AS branch_name, " .
                "DATE_FORMAT({$txTable}.date, '%Y-%m') AS month_key, " .
                "{$txTable}.type, " .
                "{$txTable}.sub_type, " .
                "{$txTable}.description, " .
                "SUM(ABS({$txTable}.amount)) AS total_amount"
            )
            ->groupBy(
                "{$txTable}.employee_id",
                "{$empTable}.name",
                "{$branchTable}.name",
                DB::raw("DATE_FORMAT({$txTable}.date, '%Y-%m')"),
                "{$txTable}.type",
                "{$txTable}.sub_type",
                "{$txTable}.description"
            )
            ->orderBy("{$txTable}.employee_id")
            ->orderBy('month_key')
            ->get();

        $normalized = $rows->map(function (object $row) use ($employerType): array {
            $name = $row->description ?: ucfirst(str_replace('_', ' ', (string) ($row->sub_type ?? $row->type)));

            return [
                'employee_id' => (int) $row->employee_id,
                'employee_name' => $row->employee_name ?: 'Unknown',
                'branch_name' => $row->branch_name ?: __('Unknown Branch'),
                'month_key' => (string) $row->month_key,
                'deduction_name' => $name,
                'deduction_amount' => round((float) $row->total_amount, 2),
                'is_employer_contribution' => ((string) $row->type) === $employerType,
            ];
        });

        if (!empty($filters->deductionTypes)) {
            $normalized = $normalized->filter(function (array $row) use ($filters): bool {
                return in_array($row['deduction_name'], $filters->deductionTypes, true);
            })->values();
        }

        if ($normalized->isEmpty()) {
            return $this->emptyResponse($filters);
        }

        // Aggregate deductions by Year-Month (keeping employee deductions separate from employer contributions)
        $monthlyDeductions = $normalized
            ->groupBy('month_key')
            ->sortKeys()
            ->map(function ($monthRows, string $monthKey): array {
                return $this->buildMonthEntry($monthRows, $monthKey);
            })
            ->values()
            ->all();

        // Details per employee
        $employeesDeductions = $normalized
            ->groupBy('employee_id')
            ->map(function ($employeeRows, int|string $employeeId): array {
                $first = $employeeRows->first();

                $employeeMonthly = $employeeRows
                    ->groupBy('month_key')
                    ->sortKeys()
                    ->map(function ($monthRows, string $monthKey): array {
                        return $this->buildMonthEntry($monthRows, $monthKey);
                    })
                    ->values()
                    ->all();

                $employeeTotal = round(
                    (float) $employeeRows->where('is_employer_contribution', false)->sum('deduction_amount'),
                    2
                );
                $employerTotal = round(
                    (float) $employeeRows->where('is_employer_contribution', true)->sum('deduction_amount'),
                    2
                );

                return [
                    'employee_id' => (int) $employeeId,
                    'employee_name' => $first['employee_name'],
                    'branch_name' => $first['branch_name'],
                    'monthly_deductions' => $employeeMonthly,
                    'total_deductions' => $employeeTotal,
                    'total_employer_contributions' => $employerTotal,
                ];
            })
            ->values()
            ->all();

        $grandTotal = round(
            (float) $normalized->where('is_employer_contribution', false)->sum('deduction_amount'),
            2
        );
        $grandEmployerTotal = round(
            (float) $normalized->where('is_employer_contribution', true)->sum('deduction_amount'),
            2
        );

        return [
            'report_title' => $this->resolveReportTitle($filters),
            'from_date' => $filters->fromDate->format('Y-m-d'),
            'to_date' => $filters->toDate->format('Y-m-d'),
            'employee_id' => $filters->employeeId,
            'branch_ids' => $filters->branchIds,
            'include_employer_contribution' => $filters->includeEmployerContribution,
            'monthly_deductions' => $monthlyDeductions,
            'employees_deductions' => $employeesDeductions,
            'grand_total' => $grandTotal,
            'grand_employer_total' => $grandEmployerTotal,
            'transactions' => collect(),
        ];
    }

    /**
     * Build a single month aggregate entry, keeping employer contributions separate from deduction totals.
     */
    private function buildMonthEntry(\Illuminate\Support\Collection $monthRows, string $monthKey): array
    {
        $deductionsList = $monthRows
            ->groupBy(fn (array $row): string => ($row['is_employer_contribution'] ? '1|' : '0|') . $row['deduction_name'])
            ->map(function ($group): array {
                $first = $group->first();

                return [
                    'deduction_name' => $first['deduction_name'],
                    'deduction_amount' => round((float) $group->sum('deduction_amount'), 2),
                    'is_employer_contribution' => $first['is_employer_contribution'],
                ];
            })
            ->sortBy('is_employer_contribution')
            ->values()
            ->all();

        $monthTotal = round(
            (float) $monthRows->where('is_employer_contribution', false)->sum('deduction_amount'),
            2
        );
        $monthEmployerTotal = round(
            (float) $monthRows->where('is_employer_contribution', true)->sum('deduction_amount'),
            2
        );

        return [
            'month' => $monthKey,
            'month_name' => Carbon::createFromFormat('Y-m', $monthKey)->translatedFormat('F Y'),
            'deductions_list' => $deductionsList,
            'month_total' => $monthTotal,
            'month_employer_total' => $monthEmployerTotal,
        ];
    }

    /**
     * Generate an empty payload format.
     */
    private function emptyResponse(DeductionReportFilterDTO $filters): array
    {
        return [
            'report_title' => $this->resolveReportTitle($filters),
            'from_date' => $filters->fromDate->format('Y-m-d'),
            'to_date' => $filters->toDate->format('Y-m-d'),
            'employee_id' => $filters->employeeId,
            'branch_ids' => $filters->branchIds,
            'include_employer_contribution' => $filters->includeEmployerContribution,
            'monthly_deductions' => [],
            'employees_deductions' => [],
            'grand_total' => 0.0,
            'grand_employer_total' => 0.0,
            'transactions' => collect(),
        ];
    }

    /**
     * Resolve the readable title for the report based on filters.
     */
    private function resolveReportTitle(DeductionReportFilterDTO $filters): string
    {
        if ($filters->employeeId) {
            return Employee::find($filters->employeeId)?->name ?? 'Unknown Employee';
        }

        if (!empty($filters->branchIds)) {
            $branches = Branch::whereIn('id', $filters->branchIds)->pluck('name');
            if ($branches->count() > 2) {
                return __('Multiple Branches');
            }
            return $branches->isNotEmpty() ? $branches->join(' & ') . ' - ' . __('Branch') : 'Unknown Branch';
        }

        return __('All Employees');
    }
}
