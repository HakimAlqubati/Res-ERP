<?php
// File: app/Http/Controllers/Api/Inventory/InventoryReportController.php
namespace App\Http\Controllers\Api\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\UnitPrice;
use App\Services\Inventory\InventoryBalanceService;
use Illuminate\Http\Request;
use App\Services\Inventory\Reports\InventoryReport;
use App\Services\Inventory\Dto\InventoryFiltersDTO;
use App\Services\Inventory\Dto\InventoryRowDTO;

class InventoryApiController extends Controller
{
    public function __construct(private InventoryReport $report) {}
    // GET /api/inventory/remaining?product_id=&store_id=
    public function remaining(Request $r)
    {

        if (!$r->filled('store_id')) {
            return response()->json(['error' => 'store_id is required'], 400);
        }

        $storeId = (int) $r->integer('store_id');

        // 1) التزامن مع كل الطرق الغبية التي يرسل بها البشر البراميتر
        $raw = $r->input('product_ids', []);
        if (is_string($raw)) {
            // "1,2,3"
            $raw = array_filter(array_map('trim', explode(',', $raw)));
        }

        // 2) اجمع من product_ids[] أو string، وأضف product_id المفرد لو موجود
        $productIds = collect((array) $raw)
            ->merge($r->filled('product_id') ? [(int) $r->integer('product_id')] : [])
            ->map(fn($v) => (int) $v)
            ->filter(fn($v) => $v > 0)
            ->unique()
            ->values()
            ->all();

            
            // $productIds = Product::select('id')->get()->pluck('id')->toArray();
            // dd($productIds);
        $dateFrom = $r->filled('date_from') ? (string) $r->input('date_from') : null;
        $dateTo = $r->filled('inventory_date')
            ? (string) $r->input('inventory_date')
            : ($r->filled('date_to') ? (string) $r->input('date_to') : null);

        $filters = new InventoryFiltersDTO(
            storeId: $storeId, // إجباري
            categoryId: $r->filled('category_id') ? (int) $r->integer('category_id') : null,
            productIds: !empty($productIds) ? $productIds : null,
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            perPage: null,
            page: null
        );
        $result = $this->report->run($filters);
        // dd($result);
        $data = $result['data'] ?? [];

        if ($r->filled('inventory_date') && ! empty($data)) {
            $balanceService = app(InventoryBalanceService::class);
            $rowProductIds = array_map(fn ($row) => (int) $row->productId, $data);
            $baseBalances = $balanceService->getBaseBalancesAsOfDate($storeId, $rowProductIds, $dateTo);

            $pkgSizes = UnitPrice::whereIn('product_id', array_unique($rowProductIds))
                ->get(['product_id', 'unit_id', 'package_size'])
                ->keyBy(fn ($up) => $up->product_id . '_' . $up->unit_id);

            $data = array_map(function (InventoryRowDTO $row) use ($baseBalances, $pkgSizes, $balanceService) {
                $baseBalance = $baseBalances[$row->productId] ?? 0.0;
                $pkgSize = (float) ($pkgSizes[$row->productId . '_' . $row->unitId]->package_size ?? 1);
                $remainingQty = $balanceService->convertBaseBalanceToUnit($baseBalance, $pkgSize);

                return new InventoryRowDTO(
                    productId: $row->productId,
                    productCode: $row->productCode,
                    productName: $row->productName,
                    unitId: $row->unitId,
                    unitName: $row->unitName,
                    remainingQty: $remainingQty,
                    remainingQtyBase: $baseBalance,
                    price: $row->price,
                    priceSource: $row->priceSource,
                    storeId: $row->storeId,
                    minimumQty: $row->minimumQty,
                    belowMinimum: $row->minimumQty !== null && $remainingQty < $row->minimumQty,
                );
            }, $data);
        }

        return response()->json([
            'product_id' => (int) $r->integer('product_id'),
            'store_id' => (int) $r->integer('store_id'),
            'data' => $data,
        ]);
    }

    // GET /api/inventory/filters
    public function filters()
    {
        // ضع مصادرك الحقيقية إن أردت. هذا مجرد هيكل بسيط.
        return response()->json([
            'categories' => [],
            'stores' => [],
            'movement_types' => ['in', 'out'],
        ]);
    }
}
