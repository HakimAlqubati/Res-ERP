<?php

declare(strict_types=1);

namespace App\Services\Stock\StockInventory;

use App\Models\Product;
use App\Models\UnitPrice;
use Illuminate\Support\Collection;

class StockInventoryRowBuilder
{
    /**
     * Resolve the default supply-out unit price for a product according to unit preference.
     *
     * @param  Collection<int, UnitPrice>  $unitPrices
     */
    public function resolvePreferredUnit(Collection $unitPrices, string $unitPreference = 'smallest'): ?UnitPrice
    {
        if ($unitPrices->isEmpty()) {
            return null;
        }

        return $unitPreference === 'smallest'
            ? $unitPrices->sortBy('package_size')->first()
            : $unitPrices->sortByDesc('package_size')->first();
    }

    /**
     * Build a single Livewire/Filament repeater row matching StockInventoryForm schema.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $unitBalancesByProduct
     * @return array<string, mixed>
     */
    public function buildRow(
        Product $product,
        ?int $unitId,
        array $unitBalancesByProduct,
        ?float $physicalQtyOverride = null
    ): array {
        $unitPrices        = $product->supplyOutUnitPrices ?? collect();
        $rowUnitsCache     = $unitPrices->pluck('unit.name', 'unit_id')->toArray();
        $rowInventoryCache = $unitBalancesByProduct[$product->id] ?? [];

        $unitBalance     = $unitId !== null ? ($rowInventoryCache[$unitId] ?? []) : [];
        $matchedUnit     = $unitId !== null ? $unitPrices->firstWhere('unit_id', $unitId) : null;
        $defaultPackage  = $this->normalizeFloat($unitBalance['package_size'] ?? $matchedUnit?->package_size ?? 0);
        $defaultRemain   = $this->normalizeFloat($unitBalance['remaining_qty'] ?? 0);
        $physicalQty     = $physicalQtyOverride !== null
            ? $this->normalizeFloat($physicalQtyOverride)
            : $this->normalizeFloat(max(0.0, $defaultRemain));

        return [
            'product_id'        => $product->id,
            'unit_id'           => $unitId,
            'package_size'      => $defaultPackage,
            'system_quantity'   => $defaultRemain,
            'physical_quantity' => $physicalQty,
            'difference'        => $this->normalizeFloat(round($physicalQty - $defaultRemain, 4)),
            'rowInventoryCache' => $rowInventoryCache,
            'rowUnitsCache'     => $rowUnitsCache,
        ];
    }

    /**
     * Split flat inventory rows into 1-indexed pages matching StockInventoryForm pagination state.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function paginateRows(array $rows, int $perPage = 20): array
    {
        if (empty($rows)) {
            return [];
        }

        $chunks = array_chunk(array_values($rows), max(1, $perPage));
        $pages  = [];

        foreach ($chunks as $index => $chunk) {
            $pages[$index + 1] = $chunk;
        }

        return $pages;
    }

    /**
     * Normalize floating-point zero (-0.0) and non-finite values to 0.0
     * so JSON serialization remains identical across Livewire snapshots.
     */
    public function normalizeFloat(mixed $value): float
    {
        $float = (float) $value;

        if (! is_finite($float) || $float == 0) {
            return 0.0;
        }

        return $float;
    }
}
