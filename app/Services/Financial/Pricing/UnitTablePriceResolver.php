<?php

namespace App\Services\Financial\Pricing;

use App\Contracts\InventoryPriceResolver;
use App\Models\FinancialCategory;
use App\Models\StockInventory;
use App\Models\UnitPrice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Resolves prices from the `unit_prices` table (static/standard pricing).
 *
 * For finalized inventories, restores historical unit prices as of finalization
 * using `product_price_histories` so past stocktake valuations never drift when
 * `unit_prices` is later updated.
 */
class UnitTablePriceResolver implements InventoryPriceResolver
{
    public function resolveForInventory(StockInventory $inventory): Collection
    {
        $inventory->loadMissing('details');

        $productIds = $inventory->details->pluck('product_id')->unique()->values();
        $unitIds    = $inventory->details->pluck('unit_id')->unique()->values();

        if ($productIds->isEmpty()) {
            return collect();
        }

        // ── Single batch query instead of N calls to getUnitPrice() ──
        $prices = DB::table('unit_prices')
            ->whereNull('deleted_at')
            ->whereIn('product_id', $productIds)
            ->whereIn('unit_id', $unitIds)
            ->get(['product_id', 'unit_id', 'price'])
            ->keyBy(fn($row) => $row->product_id . '_' . $row->unit_id);

        $historicalPrices = $this->loadHistoricalPrices($inventory, $productIds, $unitIds);

        // Build result keyed by "productId_unitId"
        $result = collect();

        foreach ($inventory->details as $detail) {
            $key = $detail->product_id . '_' . $detail->unit_id;

            if ($result->has($key)) {
                continue; // already resolved (duplicate product+unit pair)
            }

            $hist = $historicalPrices->get($key);
            $row  = $prices->get($key);

            $result->put($key, (object) [
                'unit_price' => (float) ($hist ? $hist->old_price : ($row->price ?? 0)),
                'source'     => 'unit_table',
            ]);
        }

        return $result;
    }

    private function loadHistoricalPrices(StockInventory $inventory, Collection $productIds, Collection $unitIds): Collection
    {
        if (! $inventory->finalized || $inventory->wasChanged('finalized')) {
            return collect();
        }

        $asOf = $this->resolveFinalizedTimestamp($inventory);

        if (! $asOf) {
            return collect();
        }

        return DB::table('product_price_histories')
            ->whereNull('product_item_id')
            ->where('source_type', UnitPrice::class)
            ->whereIn('product_id', $productIds)
            ->whereIn('unit_id', $unitIds)
            ->where('created_at', '>', $asOf)
            ->whereNotNull('old_price')
            ->orderBy('id', 'asc')
            ->get(['product_id', 'unit_id', 'old_price'])
            ->unique(fn($row) => $row->product_id . '_' . $row->unit_id)
            ->keyBy(fn($row) => $row->product_id . '_' . $row->unit_id);
    }

    private function resolveFinalizedTimestamp(StockInventory $inventory): ?string
    {
        $closingAt = DB::table('financial_transactions')
            ->where('reference_type', StockInventory::class)
            ->where('reference_id', $inventory->id)
            ->where('type', FinancialCategory::TYPE_INCOME)
            ->whereNull('deleted_at')
            ->value('created_at');

        if ($closingAt) {
            return (string) $closingAt;
        }

        $adjustedAt = DB::table('stock_adjustment_details')
            ->where('source_type', StockInventory::class)
            ->where('source_id', $inventory->id)
            ->whereNull('deleted_at')
            ->max('created_at');

        if ($adjustedAt) {
            return (string) $adjustedAt;
        }

        $updatedAt = $inventory->getRawOriginal('updated_at');

        return $updatedAt ? (string) $updatedAt : null;
    }
}
