<?php

declare(strict_types=1);

namespace App\Modules\Stock\Actions\Cancellation;

use App\Models\GoodsReceivedNote;
use App\Models\InventoryTransaction;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseReturn;
use App\Modules\Stock\Jobs\SyncProductCurrentBatchPriceJob;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Multitenancy\Contracts\IsTenant;

final class CancelPurchaseInvoiceAction
{
    public function __construct(
        private ValidateInboundCancellationStockAction $stockGuard,
    ) {}

    public function execute(PurchaseInvoice $invoice, string $reason, ?int $cancellerId = null): array
    {
        $reason = trim($reason);
        $cancellerId ??= Auth::id();

        if ($error = $this->validateCancellation($invoice, $reason)) {
            return $this->failure($error);
        }

        return DB::transaction(function () use ($invoice, $reason, $cancellerId) {
            $lockedInvoice = PurchaseInvoice::query()
                ->whereKey($invoice->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedInvoice->cancelled) {
                return $this->failure('The invoice has already been cancelled.');
            }

            $inboundTransactions = $this->collectInboundTransactions($lockedInvoice);

            if ($inboundTransactions->isEmpty()) {
                return $this->failure($this->missingTransactionsMessage($lockedInvoice));
            }

            if ($stockError = $this->stockGuard->execute($inboundTransactions, 'invoice')) {
                return $this->failure($stockError);
            }

            $affectedItems = $this->deleteTransactionsIndividually($inboundTransactions);

            if (! $this->markInvoiceCancelled($lockedInvoice, $reason, $cancellerId)) {
                return $this->failure('Invoice cancellation failed.');
            }

            $this->cancelLinkedGrnIfPresent($lockedInvoice, $reason, $cancellerId);

            DB::afterCommit(fn() => $this->dispatchBatchPriceSync($affectedItems));

            return $this->success('Invoice cancelled successfully.');
        });
    }

    private function validateCancellation(PurchaseInvoice $invoice, string $reason): ?string
    {
        if ($invoice->cancelled) {
            return 'The invoice has already been cancelled.';
        }

        if ($reason === '') {
            return 'Cancellation reason is required.';
        }

        if ($invoice->has_outbound_transactions) {
            return 'Cannot cancel the invoice: outbound transactions exist.';
        }

        if ($this->hasApprovedReturns($invoice)) {
            return 'Cannot cancel invoice: approved purchase returns exist against this invoice.';
        }

        return null;
    }

    private function hasApprovedReturns(PurchaseInvoice $invoice): bool
    {
        return $invoice->returns()
            ->where('status', PurchaseReturn::STATUS_APPROVED)
            ->exists();
    }

    private function collectInboundTransactions(PurchaseInvoice $invoice): Collection
    {
        $directTransactions = InventoryTransaction::query()
            ->where('transactionable_type', PurchaseInvoice::class)
            ->where('transactionable_id', $invoice->id)
            ->where('movement_type', InventoryTransaction::MOVEMENT_IN)
            ->get();

        $grn = $invoice->grn;
        if (! $grn) {
            return $directTransactions;
        }

        $grnTransactions = InventoryTransaction::query()
            ->where('transactionable_type', GoodsReceivedNote::class)
            ->where('transactionable_id', $grn->id)
            ->where('movement_type', InventoryTransaction::MOVEMENT_IN)
            ->get();

        return $directTransactions->merge($grnTransactions)->unique('id')->values();
    }

    private function deleteTransactionsIndividually(Collection $transactions): Collection
    {
        $affectedItems = $transactions
            ->map(fn(InventoryTransaction $tx) => [
                'product_id' => (int) $tx->product_id,
                'store_id'   => (int) $tx->store_id,
            ])
            ->unique(fn(array $item) => $item['product_id'] . '_' . $item['store_id'])
            ->values();

        $transactions->each->delete();

        return $affectedItems;
    }

    private function markInvoiceCancelled(PurchaseInvoice $invoice, string $reason, ?int $cancellerId): bool
    {
        return $invoice->update([
            'cancelled'     => true,
            'cancel_reason' => $reason,
            'cancelled_by'  => $cancellerId,
        ]);
    }

    private function cancelLinkedGrnIfPresent(PurchaseInvoice $invoice, string $reason, ?int $cancellerId): void
    {
        $grn = GoodsReceivedNote::query()
            ->where('purchase_invoice_id', $invoice->id)
            ->lockForUpdate()
            ->first();

        if (! $grn || $grn->isCancelled()) {
            return;
        }

        $grn->update([
            'status'        => GoodsReceivedNote::STATUS_CANCELLED,
            'cancelled'     => true,
            'cancel_reason' => $reason,
            'cancelled_by'  => $cancellerId,
        ]);
    }

    private function dispatchBatchPriceSync(Collection $affectedItems): void
    {
        $tenantId = app(IsTenant::class)::current()?->id;

        foreach ($affectedItems as $item) {
            try {
                SyncProductCurrentBatchPriceJob::dispatch(
                    $item['product_id'],
                    $item['store_id'],
                    $tenantId
                )->onConnection('tenant');
            } catch (\Throwable $e) {
                Log::warning("Failed to dispatch SyncProductCurrentBatchPriceJob on invoice cancellation: {$e->getMessage()}");
            }
        }
    }

    private function missingTransactionsMessage(PurchaseInvoice $invoice): string
    {
        $grn = $invoice->grn;

        return $grn
            ? "Cannot cancel the invoice: it has no inventory transactions. However, it may be linked to GRN #{$grn->id}."
            : 'Cannot cancel the invoice: it has no inventory transactions.';
    }

    private function success(string $message): array
    {
        return ['status' => true, 'message' => $message];
    }

    private function failure(string $message): array
    {
        return ['status' => false, 'message' => $message];
    }
}
