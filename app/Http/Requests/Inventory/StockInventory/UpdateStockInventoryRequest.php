<?php

namespace App\Http\Requests\Inventory\StockInventory;

use App\Models\UnitPrice;
use App\Services\Inventory\InventoryBalanceService;
use Illuminate\Foundation\Http\FormRequest;

class UpdateStockInventoryRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'inventory_date' => ['sometimes', 'date', 'before_or_equal:today'],
            'store_id' => ['sometimes', 'integer', 'exists:stores,id'],
            'responsible_user_id' => ['sometimes', 'integer', 'exists:users,id'],
            'finalized' => ['sometimes', 'boolean'],

            // Details validation (optional for update)
            'details' => ['sometimes', 'array'],
            'details.*.product_id' => ['required_with:details', 'integer', 'exists:products,id'],
            'details.*.unit_id' => ['required_with:details', 'integer', 'exists:units,id'],
            'details.*.physical_quantity' => ['required_with:details', 'numeric', 'min:0'],
            'details.*.system_quantity' => ['required_with:details', 'numeric'],
            'details.*.package_size' => ['required_with:details', 'numeric', 'min:0.01'],
            'details.*.is_adjustmented' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Configure the validator instance.
     */
    public function withValidator($validator)
    {
        $validator->after(function ($validator) {
            if (!$this->has('details')) {
                return;
            }

            // Get store_id and inventory_date from request or from existing inventory
            $inventory = $this->route('id') ? \App\Models\StockInventory::find($this->route('id')) : null;
            $storeId = (int) ($this->input('store_id') ?: ($inventory?->store_id ?? 0));
            $inventoryDate = $this->input('inventory_date') ?: ($inventory?->inventory_date ? (string) $inventory->inventory_date : now()->toDateString());

            if (!$storeId) {
                return;
            }

            $details = $this->input('details', []);
            $balanceService = app(InventoryBalanceService::class);
            $productIds = array_column($details, 'product_id');
            $baseBalances = $balanceService->getBaseBalancesAsOfDate($storeId, $productIds, $inventoryDate);

            foreach ($details as $index => $detail) {
                if (!isset($detail['product_id'], $detail['unit_id'], $detail['system_quantity'])) {
                    continue;
                }

                // Get product and unit names
                $product = \App\Models\Product::find($detail['product_id']);
                $unit = \App\Models\Unit::find($detail['unit_id']);

                $productName = $product?->name ?? "Product #{$detail['product_id']}";
                $unitName = $unit?->name ?? "Unit #{$detail['unit_id']}";

                // Get actual quantity from remaining_quantity in inventory_transactions as of inventory_date
                $pkgSize = isset($detail['package_size'])
                    ? (float) $detail['package_size']
                    : (float) (UnitPrice::getPackageSize((int) $detail['product_id'], (int) $detail['unit_id']) ?? 0);

                $actualQuantity = $balanceService->convertBaseBalanceToUnit(
                    $baseBalances[(int) $detail['product_id']] ?? 0.0,
                    $pkgSize
                );

                $systemQuantity = (float) $detail['system_quantity'];

                // Validate system_quantity matches actual inventory
                if (abs($systemQuantity - $actualQuantity) > 0.0001) {
                    $validator->errors()->add(
                        "details.{$index}.system_quantity",
                        "Product '{$productName}' (Unit: {$unitName}): The system quantity ({$systemQuantity}) does not match the actual inventory quantity ({$actualQuantity})"
                    );
                }

                if (isset($detail['package_size'])) {
                    $unitPriceExists = \App\Models\UnitPrice::where('product_id', $detail['product_id'])
                        ->where('unit_id', $detail['unit_id'])
                        ->where('package_size', $detail['package_size'])
                        ->exists();

                    if (!$unitPriceExists) {
                        $validator->errors()->add(
                            "details.{$index}.unit_id",
                            "Product '{$productName}' (Unit: {$unitName}): The combination of unit and package size does not match the product's unit prices."
                        );
                    }
                }
            }
        });
    }

    /**
     * Get custom messages for validator errors.
     */
    public function messages(): array
    {
        return [
            'inventory_date.date' => 'The inventory date must be a valid date',
            'store_id.exists' => 'The selected store does not exist',
            'responsible_user_id.exists' => 'The selected user does not exist',
            'details.*.product_id.required_with' => 'The product is required in details',
            'details.*.product_id.exists' => 'The selected product does not exist',
            'details.*.unit_id.required_with' => 'The unit is required in details',
            'details.*.unit_id.exists' => 'The selected unit does not exist',
            'details.*.physical_quantity.required_with' => 'The physical quantity is required',
            'details.*.physical_quantity.min' => 'The physical quantity must be zero or greater',
            'details.*.package_size.required_with' => 'The package size is required',
            'details.*.package_size.min' => 'The package size must be greater than zero',
        ];
    }
}
