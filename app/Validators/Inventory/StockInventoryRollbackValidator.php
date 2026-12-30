<?php

namespace App\Validators\Inventory;

use App\Models\InventoryTransaction;
use App\Models\StockAdjustmentDetail;
use App\Models\StockInventory;
use Exception;
use Illuminate\Support\Collection;

class StockInventoryRollbackValidator
{
    /**
     * Validate that a finalized StockInventory can be safely rolled back.
     *
     * @throws Exception
     */
    public static function validate(StockInventory $inventory): void
    {
        $blockingTransactions = self::getBlockingOutboundTransactions($inventory);

        if ($blockingTransactions->isNotEmpty()) {
            $productNames = self::formatProductNames($blockingTransactions);

            throw new Exception("Cannot rollback: Stock has outbound movements after stocktake for ({$productNames}).");
        }
    }

    /**
     * Get all outbound transactions that block rolling back this inventory.
     */
    public static function getBlockingOutboundTransactions(StockInventory $inventory): Collection
    {
        $adjDetailIds = self::getAdjustmentDetailIds($inventory);

        if ($adjDetailIds->isEmpty()) {
            return collect();
        }

        $inboundTransactions = self::getInboundAdjustmentTransactions($adjDetailIds);

        if ($inboundTransactions->isEmpty()) {
            return collect();
        }

        $directlyConsumed = self::getDirectlyConsumedOutboundTransactions($inboundTransactions);
        $subsequentOutbound = self::getSubsequentOutboundTransactions($inboundTransactions, $adjDetailIds);

        return $directlyConsumed
            ->merge($subsequentOutbound)
            ->unique('id')
            ->values();
    }

    private static function getAdjustmentDetailIds(StockInventory $inventory): Collection
    {
        return StockAdjustmentDetail::withTrashed()
            ->where('source_id', $inventory->id)
            ->where('source_type', StockInventory::class)
            ->pluck('id');
    }

    private static function getInboundAdjustmentTransactions(Collection $adjDetailIds): Collection
    {
        return InventoryTransaction::withTrashed()
            ->whereIn('transactionable_id', $adjDetailIds)
            ->where('transactionable_type', StockAdjustmentDetail::class)
            ->where('movement_type', InventoryTransaction::MOVEMENT_IN)
            ->get(['id', 'product_id', 'store_id']);
    }

    private static function getDirectlyConsumedOutboundTransactions(Collection $inboundTransactions): Collection
    {
        return InventoryTransaction::query()
            ->whereIn('source_transaction_id', $inboundTransactions->pluck('id'))
            ->where('movement_type', InventoryTransaction::MOVEMENT_OUT)
            ->with('product:id,name,code')
            ->get();
    }

    private static function getSubsequentOutboundTransactions(Collection $inboundTransactions, Collection $adjDetailIds): Collection
    {
        $minIdByStoreProduct = $inboundTransactions
            ->groupBy(fn ($tx) => "{$tx->store_id}_{$tx->product_id}")
            ->map(fn (Collection $group) => $group->min('id'));

        return InventoryTransaction::query()
            ->where('movement_type', InventoryTransaction::MOVEMENT_OUT)
            ->whereIn('store_id', $inboundTransactions->pluck('store_id')->unique())
            ->whereIn('product_id', $inboundTransactions->pluck('product_id')->unique())
            ->where('id', '>', $inboundTransactions->min('id'))
            ->where(function ($query) use ($adjDetailIds) {
                $query->whereNull('transactionable_type')
                    ->orWhereNull('transactionable_id')
                    ->orWhere('transactionable_type', '!=', StockAdjustmentDetail::class)
                    ->orWhereNotIn('transactionable_id', $adjDetailIds);
            })
            ->with('product:id,name,code')
            ->get()
            ->filter(function ($tx) use ($minIdByStoreProduct) {
                $minInboundId = $minIdByStoreProduct->get("{$tx->store_id}_{$tx->product_id}");

                return $minInboundId !== null && $tx->id > $minInboundId;
            })
            ->values();
    }

    private static function formatProductNames(Collection $transactions): string
    {
        return $transactions
            ->map(fn ($tx) => $tx->product ? "{$tx->product->code} - {$tx->product->name}" : "Product #{$tx->product_id}")
            ->unique()
            ->implode(', ');
    }
}
