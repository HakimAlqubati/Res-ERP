<?php

namespace App\Services\HR\Applications\AdvanceRequest;

use App\Models\AdvanceRequest;
use App\Models\EmployeeAdvanceInstallment;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Single-responsibility service for recalculating remaining scheduled
 * installments and refreshing aggregate totals on an AdvanceRequest.
 */
class AdvanceInstallmentRecalculationService
{
    /**
     * Redistribute the remaining unpaid balance across scheduled installments
     * and refresh aggregate columns on the AdvanceRequest.
     */
    public function recalculateForAdvance(AdvanceRequest $advanceRequest): void
    {
        $this->redistributeRemainingInstallments($advanceRequest);
        $this->recomputeAdvanceTotals($advanceRequest);
    }

    /**
     * Recalculate amounts of remaining unpaid scheduled installments
     * so their total matches the remaining unpaid advance balance.
     */
    public function redistributeRemainingInstallments(AdvanceRequest $advanceRequest): void
    {
        $scheduledInstallments = $this->getScheduledInstallments($advanceRequest);

        if ($scheduledInstallments->isEmpty()) {
            return;
        }

        $remainingBalance = $this->calculateUnpaidBalance($advanceRequest);
        $this->applyRedistributedAmounts($scheduledInstallments, $remainingBalance);
    }

    /**
     * Refresh remaining_total, paid_installments, and deduction_ends_at
     * on the AdvanceRequest based on active installments.
     */
    public function recomputeAdvanceTotals(AdvanceRequest $advanceRequest): void
    {
        $baseQuery = $this->installmentsQuery($advanceRequest);

        $remainingTotal = (float) (clone $baseQuery)
            ->where('is_paid', false)
            ->where('status', EmployeeAdvanceInstallment::STATUS_SCHEDULED)
            ->sum('installment_amount');

        $paidCount = (clone $baseQuery)
            ->where('is_paid', true)
            ->count();

        $lastActiveDueDate = (clone $baseQuery)
            ->whereIn('status', [
                EmployeeAdvanceInstallment::STATUS_SCHEDULED,
                EmployeeAdvanceInstallment::STATUS_PAID,
            ])
            ->max('due_date');

        $advanceRequest->remaining_total   = round(max(0, $remainingTotal), 2);
        $advanceRequest->paid_installments = $paidCount;

        if ($lastActiveDueDate) {
            $advanceRequest->deduction_ends_at = Carbon::parse($lastActiveDueDate)->toDateString();
        }

        $advanceRequest->saveQuietly();
    }

    /**
     * Fetch unpaid scheduled installments ordered chronologically.
     *
     * @return Collection<int, EmployeeAdvanceInstallment>
     */
    protected function getScheduledInstallments(AdvanceRequest $advanceRequest): Collection
    {
        return $this->installmentsQuery($advanceRequest)
            ->where('is_paid', false)
            ->where('status', EmployeeAdvanceInstallment::STATUS_SCHEDULED)
            ->orderBy('due_date')
            ->orderBy('sequence')
            ->get();
    }

    /**
     * Compute the remaining unpaid balance of the advance.
     */
    protected function calculateUnpaidBalance(AdvanceRequest $advanceRequest): float
    {
        $paidAmount = (float) $this->installmentsQuery($advanceRequest)
            ->where('is_paid', true)
            ->sum('installment_amount');

        return round(max(0, (float) $advanceRequest->advance_amount - $paidAmount), 2);
    }

    /**
     * Distribute a balance evenly across installments, placing any rounding
     * difference on the final installment while preserving original_amount.
     *
     * @param Collection<int, EmployeeAdvanceInstallment> $installments
     */
    protected function applyRedistributedAmounts(Collection $installments, float $remainingBalance): void
    {
        $count = $installments->count();
        $base  = round($remainingBalance / $count, 2);
        $accumulated = round($base * ($count - 1), 2);
        $lastAmount  = round($remainingBalance - $accumulated, 2);

        foreach ($installments->values() as $index => $installment) {
            $newAmount = ($index === $count - 1) ? $lastAmount : $base;

            $installment->update([
                'original_amount'    => $installment->original_amount ?? $installment->installment_amount,
                'installment_amount' => $newAmount,
            ]);
        }
    }

    /**
     * Base query for installments belonging to the given advance request.
     */
    protected function installmentsQuery(AdvanceRequest $advanceRequest): Builder
    {
        return EmployeeAdvanceInstallment::query()->where(function (Builder $query) use ($advanceRequest) {
            $query->where('advance_request_id', $advanceRequest->id);

            if ($advanceRequest->application_id) {
                $query->orWhere(function (Builder $sub) use ($advanceRequest) {
                    $sub->whereNull('advance_request_id')
                        ->where('application_id', $advanceRequest->application_id);
                });
            }
        });
    }
}
