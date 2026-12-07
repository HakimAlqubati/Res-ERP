<?php

namespace App\Filament\Clusters\SupplierStoresReportsCluster\Resources\StockInventoryResource\Pages;

use App\Filament\Clusters\SupplierStoresReportsCluster\Resources\StockInventoryResource;
use App\Models\Product;
use App\Models\UnitPrice;
use App\Services\Inventory\InventoryBalanceService;
use App\Services\Stock\StockInventory\DTOs\StocktakeImportResult;
use App\Services\Stock\StockInventory\StockInventoryRowBuilder;
use Filament\Actions;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class CreateStockInventory extends CreateRecord
{
    protected static string $resource = StockInventoryResource::class;
    protected static bool $canCreateAnother = false;

    protected array $extraDetails = [];

    protected function getHeaderActions(): array
    {
        return [
            StockInventoryResource::exportExcelTemplateAction(
                defaultsResolver: fn (): array => [
                    'store_id'             => $this->data['store_id'] ?? getDefaultStore(),
                    'inventory_date'       => $this->data['inventory_date'] ?? now()->toDateString(),
                    'category_id'          => $this->data['category_id'] ?? null,
                    'unit_size_preference' => $this->data['unit_size_preference'] ?? 'smallest',
                ]
            ),
            StockInventoryResource::importExcelTemplateAction(
                contextResolver: fn (): array => [
                    'store_id'       => (int) ($this->data['store_id'] ?? 0),
                    'inventory_date' => (string) ($this->data['inventory_date'] ?? now()->toDateString()),
                ],
                onImported: fn (StocktakeImportResult $result) => $this->applyImportedRowsToForm($result),
            ),
        ];
    }

    /**
     * Hydrate the paginated CreateStockInventory form state from imported Excel rows.
     */
    protected function applyImportedRowsToForm(StocktakeImportResult $result): void
    {
        $perPage    = min(30, max(1, (int) ($this->data['per_page'] ?? 20)));
        $pages      = app(StockInventoryRowBuilder::class)->paginateRows($result->rows, $perPage);
        $totalPages = count($pages);

        $metaCategoryId = ($result->meta['category_id'] ?? '') !== ''
            ? (int) $result->meta['category_id']
            : null;

        $this->form->fill(array_merge($this->data ?? [], [
            'unit_size_preference' => $result->meta['unit_size_preference'] ?: ($this->data['unit_size_preference'] ?? 'smallest'),
            'category_id'          => $metaCategoryId,
            'product_ids_pool'     => $result->productIdsPool,
            'details_pages'        => $pages,
            'page_details'         => $pages[1] ?? [],
            'current_page'         => 1,
            'total_pages'          => $totalPages,
            'page_selector'        => 1,
        ]));
    }

    public function getInventoryRowData($productId, $unitId, $storeId, $inventoryDate = null): array
    {
        $unitPrice = UnitPrice::where('product_id', $productId)
            ->where('unit_id', $unitId)
            ->first();

        $packageSize = ((float) ($unitPrice?->package_size ?? 0)) + 0.0;
        $date = $inventoryDate ?: ($this->data['inventory_date'] ?? now()->toDateString());

        $remainingQty = app(InventoryBalanceService::class)->getRemainingForProductUnitAsOfDate(
            (int) $storeId,
            (int) $productId,
            (int) $unitId,
            $date,
            $packageSize > 0 ? $packageSize : null
        );

        return [
            'package_size' => $packageSize,
            'remaining_qty' => $remainingQty,
        ];
    }

    protected function afterValidate(): void
    {
        try {
            $inventory = new \App\Models\StockInventory($this->data);
            \App\Validators\Inventory\StockInventoryCreationValidator::validate($inventory);
        } catch (ValidationException $e) {
            $messages = [];
            foreach ($e->errors() as $key => $errors) {
                $messages["data.{$key}"] = $errors;
            }
            throw ValidationException::withMessages($messages);
        }
    }


    protected function handleRecordCreation(array $data): Model
    {
        // dd('sdf', $data,$this->extraDetails);
        $record = new ($this->getModel())($data);

        if (
            static::getResource()::isScopedToTenant() &&
            ($tenant = Filament::getTenant())
        ) {
            return $this->associateRecordWithTenant($record, $tenant);
        }


        $record->save();

        $record->details()->createMany($data['details']);
        return $record;
    }
    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        // جمع كل الصفحات من الكاش
        $pages       = (array) ($this->data['details_pages'] ?? []);
        $currentPage = (int) ($this->data['current_page'] ?? 1);
        $pageDetails = (array) ($this->data['page_details'] ?? []);

        // ✅ دمج الصفحة الحالية في الـ cache قبل الحفظ
        // هذا يضمن حفظ التعديلات على physical_quantity حتى لو لم يتنقل المستخدم بين الصفحات
        if (!empty($pageDetails)) {
            $pages[$currentPage] = $pageDetails;
        }

        // ترتيب الصفحات ودمجها
        ksort($pages);
        $merged = [];
        foreach ($pages as $rows) {
            foreach ((array) $rows as $row) {
                // نظّف حقول الواجهة قبل الحفظ
                unset($row['rowInventoryCache'], $row['rowUnitsCache']);
                $merged[] = $row;
            }
        }

        // ✅ إعادة تحقق سيرفري من system_quantity بحسب (store_id, inventory_date) باستعلام Batch واحد
        $storeId = (int) ($data['store_id'] ?? $this->data['store_id'] ?? 0);
        $inventoryDate = $data['inventory_date'] ?? $this->data['inventory_date'] ?? now()->toDateString();

        if ($storeId > 0 && ! empty($merged)) {
            $balanceService = app(InventoryBalanceService::class);
            $productIds = array_column($merged, 'product_id');
            $baseBalances = $balanceService->getBaseBalancesAsOfDate($storeId, $productIds, $inventoryDate);

            foreach ($merged as &$row) {
                $productId = (int) ($row['product_id'] ?? 0);
                $packageSize = (float) ($row['package_size'] ?? 0);

                if ($productId > 0 && $packageSize > 0) {
                    $systemQty = $balanceService->convertBaseBalanceToUnit(
                        $baseBalances[$productId] ?? 0.0,
                        $packageSize
                    );
                    $physicalQty = (float) ($row['physical_quantity'] ?? 0);
                    $diff = round($physicalQty - $systemQty, 4);

                    $row['system_quantity'] = $systemQty;
                    $row['difference'] = $diff == 0 ? 0.0 : $diff;
                }
            }
            unset($row);
        }

        $data['details'] = $merged;

        return $data;
    }
}
