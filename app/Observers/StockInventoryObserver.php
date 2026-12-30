<?php

namespace App\Observers;

use App\Filament\Clusters\SupplierStoresReportsCluster\Resources\StockInventoryResource;
use App\Models\StockInventory;
use App\Services\Financial\ClosingStockCalculationService;
use App\Validators\Inventory\StockInventoryCreationValidator;
use Illuminate\Support\Facades\Cache;

class StockInventoryObserver
{
    protected ClosingStockCalculationService $calculationService;
    protected \App\Services\Inventory\StockAdjustment\StockAdjustmentService $adjustmentService;

    public function __construct(
        ClosingStockCalculationService $calculationService,
        \App\Services\Inventory\StockAdjustment\StockAdjustmentService $adjustmentService
    ) {
        $this->calculationService = $calculationService;
        $this->adjustmentService = $adjustmentService;
    }

    /**
     * Handle the StockInventory "creating" event.
     */
    public function creating(StockInventory $stockInventory): void
    {
        StockInventoryCreationValidator::validate($stockInventory);
    }

    /**
     * Handle the StockInventory "created" event.
     */
    public function created(StockInventory $stockInventory): void
    {
        Cache::forget(StockInventoryResource::getNavigationBadgeCacheKey());
    }

    /**
     * Handle the StockInventory "deleted" event.
     */
    public function deleted(StockInventory $stockInventory): void
    {
        Cache::forget(StockInventoryResource::getNavigationBadgeCacheKey());
    }

    /**
     * Handle the StockInventory "restored" event.
     */
    public function restored(StockInventory $stockInventory): void
    {
        Cache::forget(StockInventoryResource::getNavigationBadgeCacheKey());
    }

    /**
     * Handle the StockInventory "updated" event.
     */
    public function updated(StockInventory $stockInventory): void
    {
        // Check if 'finalized' was changed from false to true
        if ($stockInventory->wasChanged('finalized') && $stockInventory->finalized == true) {
            // 1. Create Closing + Opening Stock transactions (single valuation pass)
            if (\Carbon\Carbon::parse($stockInventory->inventory_date)->isLastOfMonth()) {
                $this->calculationService->createStockValueTransactions($stockInventory);
            }

            // 2. Generate Stock Adjustments for differences
            $this->adjustmentService->createFromInventory($stockInventory);
        }
    }
}
