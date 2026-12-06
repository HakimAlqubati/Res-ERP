<?php

namespace App\Http\Controllers;

use App\Services\Inventory\InventoryBalanceService;
use App\Services\MultiProductsInventoryService;
use App\Services\Products\Manufacturing\ProductManufacturingService;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Equipment;
use App\Models\Order;
use App\Models\Product;

use App\Services\Firebase\FcmClient;
use App\Services\InventoryService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TestController3 extends Controller
{
    public function testInventory()
    {
        $productId = 1;
        $unitId = null;
        $inventoryService = new InventoryService($productId, $unitId);

        // Get report for a specific product and unit
        $report = $inventoryService->getInventoryReport();

        // Print or return the report as JSON
        return response()->json($report);
    }




    public function testQRCode($id)
    {
        $equipment = Equipment::findOrFail($id);

        $qrCode = [
            'id' => $equipment->id,
            'data' => url('/') . '/admin/h-r-service-request/equipment/' . $equipment->id,
            'name' => $equipment->name,
            'asset_tag' => $equipment->asset_tag
        ];

        $pdf = \Mccarlosen\LaravelMpdf\Facades\LaravelMpdf::loadView('qr-code.qrcode', compact('qrCode'), [], [
            'format' => [50, 50],
            'margin_left' => 0,
            'margin_right' => 0,
            'margin_top' => 0,
            'margin_bottom' => 0,
            'margin_header' => 0,
            'margin_footer' => 0,
        ]);

        return $pdf->download('QR-' . $equipment->asset_tag . '.pdf');
    }

    public function downloadQrSticker($id)
    {
        $equipment = Equipment::findOrFail($id);
        $url = url('/') . '/admin/h-r-service-request/equipment/' . $equipment->id;
        $code = $equipment->asset_tag;

        $pdf = \Mccarlosen\LaravelMpdf\Facades\LaravelMpdf::loadView('qr-code.sticker', compact('url', 'code'), [], [
            'format' => [50, 50],
            'margin_left' => 0,
            'margin_right' => 0,
            'margin_top' => 0,
            'margin_bottom' => 0,
            'margin_header' => 0,
            'margin_footer' => 0,
        ]);

        return $pdf->download('Sticker-' . $equipment->asset_tag . '.pdf');
    }

    public function currntStock()
    {
        $inventoryService = new MultiProductsInventoryService();
        $currentStock = $inventoryService->getInventoryReport();
        return $currentStock;
    }
    public function lowStock()
    {
        $inventoryService = new MultiProductsInventoryService();
        $lowStockProducts = $inventoryService->getProductsBelowMinimumQuantity();
        // dd($lowStockProducts);
        return $lowStockProducts;
    }

    public function getProductItems($id)
    {
        $manufacturingService = new ProductManufacturingService();
        $response = $manufacturingService->getProductItems($id);
        // dd($response['product_items'],$response['unit_prices']);
        return $response;
    }

    public function sendFCM(Request $request)
    {
        return sendNotification(
            $request->token,
            $request->title,
            $request->body
        );
    }
    public function printStock()
    {
        $storeId = (int) (request('store_id') ?: getDefaultStore());
        $categoryId = request('category_id');
        $date = request('date') ?: now()->toDateString();

        $store = \App\Models\Store::find($storeId);
        $category = $categoryId ? \App\Models\Category::find($categoryId) : null;

        $products = Product::active()
            ->when($categoryId, function ($query) use ($categoryId) {
                return $query->where('category_id', $categoryId);
            })
            ->with(['supplyOutUnitPrices.unit', 'category']) // Load unit name & category
            ->get(['name', 'category_id', 'id', 'code']);

        $unitBalances = app(InventoryBalanceService::class)
            ->getUnitBalancesForProducts($storeId, $products, $date, 'supplyOutUnitPrices');

        return view(
            'filament.clusters.inventory-management-cluster.resources.stock-inventory-resource.pages.stock-print',
            compact('products', 'store', 'category', 'storeId', 'date', 'unitBalances')
        );
    }
    public function getEmployeesWithOddAttendances($startDate = null, $endDate = null, $branchId = null)
    {
        if (!$startDate && !$endDate) {
            $startDate = $_GET['start_date'];
            $endDate = $_GET['end_date'];
            $branchId = 5;
        }

        $startDate = Carbon::parse($startDate);
        $endDate = Carbon::parse($endDate);

        // Initialize an array to hold the result data
        $result = [];

        // Loop through the date range and get attendance data for each day
        $currentDate = $startDate;
        while ($currentDate <= $endDate) {
            $oddEmployeeIds = DB::table('hr_attendances')
                ->select('employee_id')
                ->whereDate('check_date', $currentDate)
                ->where('accepted', 1)
                ->groupBy('employee_id')
                ->havingRaw('COUNT(*) % 2 != 0')
                ->pluck('employee_id');

            $employees = Employee::with(['attendances' => function ($query) use ($currentDate) {
                $query->where('check_date', $currentDate)
                    ->where('accepted', 1)
                    ->select('id', 'check_date', 'check_time', 'check_type', 'employee_id', 'accepted', 'period_id');
            }])
                ->whereIn('id', $oddEmployeeIds)
                ->when($branchId, function ($query) use ($branchId) {
                    $query->where('branch_id', $branchId);
                })
                ->select('id', 'name')
                ->get();

            // For each employee, predict the next expected check-in or check-out
            foreach ($employees as $employee) {
                $lastAttendance = $employee->attendances->last();

                // Predict next attendance (check-in or check-out)
                $prediction = null;
                if ($lastAttendance) {
                    if ($lastAttendance->check_type == 'checkin') {
                        $prediction = 'checkout';  // If last attendance was check-in, predict checkout next
                    } elseif ($lastAttendance->check_type == 'checkout') {
                        $prediction = 'checkin';  // If last attendance was check-out, predict checkin next
                    }
                }

                // Add the prediction to the employee data
                $employee->prediction = $prediction;
            }

            // Add the data for the current date (group by date)
            $result[$currentDate->toDateString()] = [
                'employees' => $employees
            ];

            // Move to the next date
            $currentDate->addDay();
        }

        return $result;
        // Return the grouped result
        return response()->json($result);
    }
    public function testGetBranches()
    {
        $branches = Branch::active()
            ->activePopups()
            ->get(['id', 'name', 'type', 'start_date', 'end_date']);
        return response()->json($branches);
    }
}
