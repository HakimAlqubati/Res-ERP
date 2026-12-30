<?php

declare(strict_types=1);

namespace App\Modules\Stock\Actions\Cancellation;

use App\Models\InventoryTransaction;
use App\Services\Inventory\InventoryBalanceService;
use Illuminate\Support\Collection;

final class ValidateInboundCancellationStockAction
{
    private const FLOAT_EPSILON = 0.0001;

    public function __construct(
        private InventoryBalanceService $balanceService,
    ) {}

    /**
     * Validate that inbound transactions have no linked outbound movements
     * and that deleting them will not drive any (product, store) balance negative.
     *
     * Returns an error message string if blocked, or null if safe to cancel.
     */
    public function execute(Collection $inboundTransactions, string $entityLabel): ?string
    {
        if ($inboundTransactions->isEmpty()) {
            return null;
        }

        if ($this->hasLinkedOutboundTransactions($inboundTransactions)) {
            return "Cannot cancel the {$entityLabel}: outbound transactions exist.";
        }

        return $this->findInsufficientBalanceError($inboundTransactions, $entityLabel);
    }

    private function hasLinkedOutboundTransactions(Collection $inboundTransactions): bool
    {
        $inboundIds = $inboundTransactions->pluck('id')->filter()->values();

        if ($inboundIds->isEmpty()) {
            return false;
        }

        return InventoryTransaction::query()
            ->whereIn('source_transaction_id', $inboundIds)
            ->where('movement_type', InventoryTransaction::MOVEMENT_OUT)
            ->exists();
    }

    private function findInsufficientBalanceError(Collection $inboundTransactions, string $entityLabel): ?string
    {
        $grouped = $inboundTransactions->groupBy(
            fn(InventoryTransaction $tx) => $tx->product_id . '_' . $tx->store_id
        );

        foreach ($grouped as $group) {
            /** @var InventoryTransaction $first */
            $first = $group->first();
            $productId = (int) $first->product_id;
            $storeId = (int) $first->store_id;

            if (! $productId || ! $storeId) {
                continue;
            }

            $removingBaseQty = $this->sumBaseQuantity($group);
            $currentBaseBalance = $this->balanceService->getCurrentBaseBalance($productId, $storeId);

            if (($currentBaseBalance - $removingBaseQty) < -self::FLOAT_EPSILON) {
                $productName = $first->product?->name ?? "#{$productId}";

                return "Cannot cancel the {$entityLabel}: insufficient remaining stock for product ({$productName}); part of the received quantity has already been consumed.";
            }
        }

        return null;
    }

    private function sumBaseQuantity(Collection $transactions): float
    {
        return (float) $transactions->sum(
            fn(InventoryTransaction $tx) => (float) $tx->quantity * (float) ($tx->package_size ?: 1)
        );
    }
}
