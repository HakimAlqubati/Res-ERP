<?php

declare(strict_types=1);

namespace App\Exports\StocktakeTemplate;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Services\Inventory\InventoryBalanceService;
use App\Services\Stock\StockInventory\StockInventoryRowBuilder;
use App\Services\Stock\StockInventory\StocktakeTemplateSignatureService;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class StocktakeTemplateExport implements WithMultipleSheets
{
    private readonly int $storeId;
    private readonly string $inventoryDate;
    private readonly ?int $categoryId;
    private readonly string $unitPreference;
    private readonly bool $blindCount;

    public function __construct(
        int $storeId,
        string $inventoryDate,
        ?int $categoryId = null,
        string $unitPreference = 'smallest',
        bool $blindCount = false,
    ) {
        $this->storeId        = $storeId;
        $this->inventoryDate  = $inventoryDate;
        $this->categoryId     = $categoryId ?: null;
        $this->unitPreference = in_array($unitPreference, ['smallest', 'largest'], true) ? $unitPreference : 'smallest';
        $this->blindCount     = $blindCount;
    }

    /**
     * @return array<int, object>
     */
    public function sheets(): array
    {
        $rowBuilder       = app(StockInventoryRowBuilder::class);
        $balanceService   = app(InventoryBalanceService::class);
        $signatureService = app(StocktakeTemplateSignatureService::class);

        $storeName    = (string) (Store::whereKey($this->storeId)->value('name') ?? "Store #{$this->storeId}");
        $categoryName = $this->categoryId
            ? (string) (Category::whereKey($this->categoryId)->value('name') ?? "Category #{$this->categoryId}")
            : 'All Categories';

        $products = Product::query()
            ->where('active', 1)
            ->when($this->categoryId !== null, fn ($q) => $q->where('category_id', $this->categoryId))
            ->whereHas('supplyOutUnitPrices')
            ->with(['supplyOutUnitPrices.unit:id,name', 'category:id,name'])
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'category_id']);

        $unitBalancesByProduct = $this->blindCount
            ? []
            : $balanceService->getUnitBalancesForProducts($this->storeId, $products, $this->inventoryDate);

        $rows = [];
        foreach ($products as $product) {
            $preferredUnit = $rowBuilder->resolvePreferredUnit(
                $product->supplyOutUnitPrices ?? collect(),
                $this->unitPreference
            );

            if (! $preferredUnit || ! $preferredUnit->unit_id) {
                continue;
            }

            $unitId      = (int) $preferredUnit->unit_id;
            $unitBalance = $unitBalancesByProduct[$product->id][$unitId] ?? [];
            $packageSize = $rowBuilder->normalizeFloat($unitBalance['package_size'] ?? $preferredUnit->package_size ?? 0);
            $systemQty   = $rowBuilder->normalizeFloat($unitBalance['remaining_qty'] ?? 0);

            $rows[] = [
                'code'         => (string) ($product->code ?? ''),
                'name'         => (string) ($product->name ?? ''),
                'category'     => (string) ($product->category?->name ?? '-'),
                'unit_name'    => (string) ($preferredUnit->unit?->name ?? '-'),
                'package_size' => $packageSize,
                'system_qty'   => $systemQty,
                'product_id'   => (int) $product->id,
                'unit_id'      => $unitId,
            ];
        }

        $exportedAt = now()->toIso8601String();
        $metaPayload = $signatureService->buildMetaPayload(
            storeId: $this->storeId,
            storeName: $storeName,
            inventoryDate: $this->inventoryDate,
            categoryId: $this->categoryId,
            unitPreference: $this->unitPreference,
            blindCount: $this->blindCount,
            rowCount: count($rows),
            exportedAt: $exportedAt,
        );

        return [
            new StocktakeTemplateDataSheet(
                rows: $rows,
                storeName: $storeName,
                inventoryDate: $this->inventoryDate,
                categoryName: $categoryName,
                unitPreference: $this->unitPreference,
                blindCount: $this->blindCount,
                generatedAt: now()->format('Y-m-d H:i'),
            ),
            new StocktakeTemplateMetaSheet($metaPayload),
        ];
    }
}
