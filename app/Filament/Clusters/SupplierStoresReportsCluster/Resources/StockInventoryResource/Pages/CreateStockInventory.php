<?php

namespace App\Filament\Clusters\SupplierStoresReportsCluster\Resources\StockInventoryResource\Pages;

use App\Filament\Clusters\SupplierStoresReportsCluster\Resources\StockInventoryResource;
use App\Models\Product;
use App\Models\UnitPrice;
use App\Services\Inventory\InventoryBalanceService;
use App\Services\Inventory\StockInventory\StockInventoryDraftStore;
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

        if (! empty($data['details'])) {
            $now = now();
            $rows = [];
            foreach ($data['details'] as $detail) {
                $systemQty = (float) ($detail['system_quantity'] ?? 0);
                $physicalQty = (float) ($detail['physical_quantity'] ?? 0);
                $rows[] = [
                    'stock_inventory_id' => $record->id,
                    'product_id'         => $detail['product_id'],
                    'unit_id'            => $detail['unit_id'],
                    'system_quantity'    => $systemQty,
                    'physical_quantity'  => $physicalQty,
                    'difference'         => $detail['difference'] ?? ($physicalQty - $systemQty),
                    'package_size'       => $detail['package_size'] ?? 0,
                    'is_adjustmented'    => (bool) ($detail['is_adjustmented'] ?? false),
                    'created_at'         => $now,
                    'updated_at'         => $now,
                ];
            }

            foreach (array_chunk($rows, 500) as $chunk) {
                \App\Models\StockInventoryDetail::insert($chunk);
            }
        }

        $draftKey = (string) ($this->data['draft_key'] ?? '');
        if ($draftKey !== '') {
            app(StockInventoryDraftStore::class)->forget($draftKey);
        }

        return $record;
    }
    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        // جمع كل الصفحات من StockInventoryDraftStore
        $draftKey    = (string) ($this->data['draft_key'] ?? '');
        $pages       = $draftKey !== ''
            ? app(StockInventoryDraftStore::class)->getAllPages($draftKey)
            : [];
        $currentPage = (int) ($this->data['current_page'] ?? 1);
        $pageDetails = (array) ($this->data['page_details'] ?? []);

        // ✅ دمج الصفحة الحالية في الـ cache قبل الحفظ
        // هذا يضمن حفظ التعديلات على physical_quantity حتى لو لم يتنقل المستخدم بين الصفحات
        if (! empty($pageDetails)) {
            $pages[$currentPage] = $pageDetails;
        } else {
            unset($pages[$currentPage]);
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
