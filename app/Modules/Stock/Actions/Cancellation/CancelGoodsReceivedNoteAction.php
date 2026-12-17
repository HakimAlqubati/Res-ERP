<?php

declare(strict_types=1);

namespace App\Modules\Stock\Actions\Cancellation;

use App\Models\GoodsReceivedNote;
use App\Models\InventoryTransaction;
use App\Modules\Stock\Jobs\SyncProductCurrentBatchPriceJob;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Multitenancy\Contracts\IsTenant;

final class CancelGoodsReceivedNoteAction
{
    public function __construct(
        private ValidateInboundCancellationStockAction $stockGuard,
    ) {}

    public function execute(GoodsReceivedNote $grn, string $reason, ?int $cancellerId = null): array
    {
        $reason = trim($reason);
        $cancellerId ??= Auth::id();

        if ($error = $this->validateCancellation($grn, $reason)) {
            return $this->failure($error);
        }

        return DB::transaction(function () use ($grn, $reason, $cancellerId) {
            $lockedGrn = GoodsReceivedNote::query()
                ->whereKey($grn->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedGrn->isCancelled()) {
                return $this->failure('The GRN has already been cancelled.');
            }

            $inboundTransactions = $this->collectInboundTransactions($lockedGrn);

            if ($stockError = $this->stockGuard->execute($inboundTransactions, 'GRN')) {
                return $this->failure($stockError);
            }

            $affectedItems = $this->deleteTransactionsIndividually($inboundTransactions);

            if (! $this->markGrnCancelled($lockedGrn, $reason, $cancellerId)) {
                return $this->failure('GRN cancellation failed.');
            }

            DB::afterCommit(fn() => $this->dispatchBatchPriceSync($affectedItems));

            return $this->success('GRN cancelled successfully.');
        });
    }

    private function validateCancellation(GoodsReceivedNote $grn, string $reason): ?string
    {
        if ($grn->isCancelled()) {
            return 'The GRN has already been cancelled.';
        }

        if ($reason === '') {
            return 'Cancellation reason is required.';
        }

        if ($this->hasActiveLinkedInvoice($grn)) {
            return "Cannot cancel the GRN: linked purchase invoice #{$grn->purchaseInvoice->invoice_no} must be cancelled first.";
        }

        if ($grn->has_outbound_transactions) {
            return 'Cannot cancel the GRN: outbound transactions exist.';
        }

        return null;
    }

    private function hasActiveLinkedInvoice(GoodsReceivedNote $grn): bool
    {
        return $grn->purchaseInvoice !== null && ! $grn->purchaseInvoice->cancelled;
    }

    private function collectInboundTransactions(GoodsReceivedNote $grn): Collection
    {
        return InventoryTransaction::query()
            ->where('transactionable_type', GoodsReceivedNote::class)
            ->where('transactionable_id', $grn->id)
            ->where('movement_type', InventoryTransaction::MOVEMENT_IN)
            ->get();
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

    private function markGrnCancelled(GoodsReceivedNote $grn, string $reason, ?int $cancellerId): bool
    {
        return $grn->update([
            'status'        => GoodsReceivedNote::STATUS_CANCELLED,
            'cancelled'     => true,
            'cancel_reason' => $reason,
            'cancelled_by'  => $cancellerId,
        ]);
    }

    private function dispatchBatchPriceSync(Collection $affectedItems): void
    {
        if ($affectedItems->isEmpty()) {
            return;
        }

        $tenantId = app(IsTenant::class)::current()?->id;

        foreach ($affectedItems as $item) {
            try {
                SyncProductCurrentBatchPriceJob::dispatch(
                    $item['product_id'],
                    $item['store_id'],
                    $tenantId
                )->onConnection('tenant');
            } catch (\Throwable $e) {
                Log::warning("Failed to dispatch SyncProductCurrentBatchPriceJob on GRN cancellation: {$e->getMessage()}");
            }
        }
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
