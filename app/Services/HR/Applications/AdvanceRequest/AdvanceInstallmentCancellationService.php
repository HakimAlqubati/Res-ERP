<?php

namespace App\Services\HR\Applications\AdvanceRequest;

use App\Enums\HR\Payroll\SalaryTransactionSubType;
use App\Models\AdvanceRequest;
use App\Models\EmployeeAdvanceInstallment;
use App\Models\Payroll;
use App\Models\SalaryTransaction;
use App\Traits\Scopes\BranchScope;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Single-responsibility service for cancelling a scheduled advance installment
 * when no payroll has been generated for its due period.
 */
class AdvanceInstallmentCancellationService
{
    public function __construct(
        protected AdvanceInstallmentRecalculationService $recalculationService
    ) {}

    /**
     * Determine whether the given installment is eligible for cancellation.
     */
    public function canCancel(EmployeeAdvanceInstallment $installment): bool
    {
        return $this->isScheduledUnpaid($installment)
            && ! $this->hasGeneratedPayroll($installment)
            && ! $this->hasLinkedSalaryTransaction($installment);
    }

    /**
     * Validate and cancel the installment, then recalculate remaining installments.
     *
     * @throws ValidationException
     */
    public function cancel(
        EmployeeAdvanceInstallment $installment,
        ?string $reason = null,
        ?int $cancelledById = null
    ): EmployeeAdvanceInstallment {
        $this->validateCancellation($installment);

        return DB::transaction(function () use ($installment, $reason, $cancelledById) {
            $installment->markCancelled($reason, $cancelledById);

            $advanceRequest = $this->resolveAdvanceRequest($installment);

            if ($advanceRequest) {
                $this->recalculationService->recalculateForAdvance($advanceRequest);
            }

            return $installment->fresh();
        });
    }

    /**
     * Ensure all business rules allow cancelling this installment.
     *
     * @throws ValidationException
     */
    protected function validateCancellation(EmployeeAdvanceInstallment $installment): void
    {
        if (! $this->isScheduledUnpaid($installment)) {
            throw ValidationException::withMessages([
                'installment_id' => __('lang.installment_cannot_be_cancelled_status'),
            ]);
        }

        if ($this->hasGeneratedPayroll($installment)) {
            throw ValidationException::withMessages([
                'installment_id' => __('lang.installment_cannot_cancel_payroll_exists'),
            ]);
        }

        if ($this->hasLinkedSalaryTransaction($installment)) {
            throw ValidationException::withMessages([
                'installment_id' => __('lang.installment_cannot_cancel_payroll_exists'),
            ]);
        }
    }

    /**
     * Check that the installment is still scheduled and unpaid.
     */
    protected function isScheduledUnpaid(EmployeeAdvanceInstallment $installment): bool
    {
        return ! $installment->is_paid
            && $installment->status === EmployeeAdvanceInstallment::STATUS_SCHEDULED;
    }

    /**
     * Check whether a non-cancelled payroll exists for the employee in the installment's period.
     */
    protected function hasGeneratedPayroll(EmployeeAdvanceInstallment $installment): bool
    {
        [$year, $month] = $this->resolveYearMonth($installment);

        if (! $year || ! $month) {
            return false;
        }

        return Payroll::query()
            ->withoutGlobalScope(BranchScope::class)
            ->where('employee_id', $installment->employee_id)
            ->where('year', $year)
            ->where('month', $month)
            ->where('status', '!=', Payroll::STATUS_CANCELLED)
            ->exists();
    }

    /**
     * Check whether the installment is already linked to a live salary transaction
     * (e.g. scheduled as an early installment in a pending payroll).
     */
    protected function hasLinkedSalaryTransaction(EmployeeAdvanceInstallment $installment): bool
    {
        return SalaryTransaction::query()
            ->where('reference_type', EmployeeAdvanceInstallment::class)
            ->where('reference_id', $installment->id)
            ->whereIn('sub_type', [
                SalaryTransactionSubType::ADVANCE_INSTALLMENT->value,
                SalaryTransactionSubType::EARLY_ADVANCE_INSTALLMENT->value,
            ])
            ->exists();
    }

    /**
     * Resolve year and month from installment columns or due_date fallback.
     *
     * @return array{0: ?int, 1: ?int}
     */
    protected function resolveYearMonth(EmployeeAdvanceInstallment $installment): array
    {
        if ($installment->year && $installment->month) {
            return [(int) $installment->year, (int) $installment->month];
        }

        if ($installment->due_date) {
            $date = Carbon::parse($installment->due_date);
            return [$date->year, $date->month];
        }

        return [null, null];
    }

    /**
     * Resolve the parent AdvanceRequest record.
     */
    protected function resolveAdvanceRequest(EmployeeAdvanceInstallment $installment): ?AdvanceRequest
    {
        if ($installment->advance_request_id) {
            return AdvanceRequest::find($installment->advance_request_id);
        }

        if ($installment->application_id) {
            return AdvanceRequest::where('application_id', $installment->application_id)->first();
        }

        return null;
    }
}
