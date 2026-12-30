<?php

namespace App\Repositories\Orders;

use App\Models\Category;
use App\Models\Product;
use Exception;
use App\Exports\OrdersExport;
use App\Http\Controllers\TestController3;
use App\Http\Resources\OrderResource;
use App\Interfaces\Orders\OrderRepositoryInterface;
use App\Models\Branch;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\OrderDetails;
use App\Models\Store;
use App\Models\UnitPrice;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class OrderRepository implements OrderRepositoryInterface
{

    protected $model;

    public function __construct(Order $model)
    {
        $this->model = $model;
    }

    public function index($request)
    {

        $query = Order::query();


        $query->whereHas('orderDetails');
        if ($request->has('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }

        if ($request->has('type')) {
            $query->where('type', $request->type);
        }

        $otherBranchesCategories = Branch::centralKitchens()
            ->where('id', '!=', auth()->user()?->branch?->id) // نستثني فرع المستخدم
            ->with('categories:id')
            ->get()
            ->pluck('categories')
            ->flatten()
            ->pluck('id')
            ->unique()
            ->toArray();
        if (isBranchManager()) {

            if (!isStoreManager() && auth()->user()->branch->is_kitchen) {
                if (auth()->user()->branch->manager_abel_show_orders) {
                    $query
                        ->whereIn('branch_id', DB::table('branches')
                            ->where('active', 1)->select('id')
                            ->whereNot('id', auth()->user()->branch->id)
                            ->pluck('id')->toArray())
                        ->whereHas('orderDetails.product.category', function ($q) use ($otherBranchesCategories) {
                            $q->where('is_manafacturing', true)
                                ->whereNotIn('categories.id', $otherBranchesCategories);
                        })
                        ->orWhere('branch_id', auth()->user()->branch->id)
                    ;
                } else {
                    $query
                        ->where('branch_id', auth()->user()->branch->id);
                }
            } elseif (!auth()->user()->branch->is_kitchen) {
                $query->where('branch_id', $request->user()->branch_id);
            }
        }
        if (!isStoreManager() && auth()->user()->branch->is_kitchen && auth()->user()->branch->manager_abel_show_orders) {
            $query
                ->whereIn('branch_id', DB::table('branches')
                    ->where('active', 1)->select('id')
                    ->whereNot('id', auth()->user()->branch->id)
                    ->pluck('id')->toArray())
                ->with(['orderDetails' => function ($q) use ($otherBranchesCategories) {
                    $q->where(function ($qDetail) use ($otherBranchesCategories) {
                        $qDetail->whereHas('order', function ($qOrder) {
                            $qOrder->where('branch_id', '!=', auth()->user()->branch->id);
                        })->whereHas('product.category', function ($q2) use ($otherBranchesCategories) {
                            $q2->where('is_manafacturing', true)
                                ->whereNotIn('categories.id', $otherBranchesCategories);
                        });
                    })
                        ->orWhereHas('order', function ($qOrder) {
                            // 🟢 هذا هو الطلب من نفس فرع المستخدم → لا فلترة
                            $qOrder->where('branch_id', auth()->user()->branch->id);
                        });
                }])
                ->orWhere('branch_id', auth()->user()->branch->id)
            ;
        }

        if (auth()->check() && auth()->user()->isChefAssistantInManufacturingBranch()) {
            $kitchenBranch = auth()->user()->getChefAssistantManufacturingBranch();
            $query->where(function ($q) use ($kitchenBranch) {
                $q->where('branch_id', $kitchenBranch->id)
                    ->orWhere('customer_id', auth()->id());
            });
        } elseif (
            isBranchUser() && isset(auth()->user()->branch)
        ) {
            $query->where('customer_id', auth()->user()->owner->id)
                ->where('branch_id', auth()->user()->branch_id)
            ;
        }
        if ($request->has('id')) {
            $query->where('id', $request->id);
        }

        if (isStoreManager()) {

            $query->where('status', '!=', Order::PENDING_APPROVAL);

            $customCategories = auth()->user()?->branch?->categories()->pluck('category_id')->toArray() ?? [];
            if (auth()->user()->branch?->is_central_kitchen && count($customCategories) > 0) {
                $query->whereHas('orderDetails.product.category', function ($q) use ($customCategories) {
                    $q->whereIn('categories.id', $customCategories);
                })
                    ->orWhere('customer_id', auth()->user()->id)
                ;
            }
        }
        if (isDriver()) {
            $query->whereIn('status', [
                Order::READY_FOR_DELEVIRY,
                Order::IN_TRANSIT,
            ]);
        }

        // $query->where('branch_id', '!=', auth()->user()->branch_id);

        $orders = $query->orderBy('created_at', 'DESC')->limit(60)
            ->get();

        return OrderResource::collection($orders)->filter();
    }

    public function storeWithFifo($request)
    {
        $validator = Validator::make($request->all(), [
            'order_details' => 'required|array|min:1',
            'order_details.*.product_id' => 'required',
            'order_details.*.quantity' => 'required|numeric|min:0.1',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        // Check for duplicate products in order_details
        $orderDetails = $request->input('order_details', []);
        $productIds = array_values(array_filter(array_column($orderDetails, 'product_id'), fn($id) => !is_null($id) && $id !== ''));
        $counts = array_count_values($productIds);
        $duplicateIds = array_keys(array_filter($counts, fn($c) => $c > 1));

        if (!empty($duplicateIds)) {
            $products = Product::withTrashed()->whereIn('id', $duplicateIds)->pluck('name', 'id');
            $duplicateNames = array_map(fn($id) => $products[$id] ?? "#$id", $duplicateIds);

            $totalDuplicates = count($duplicateNames);
            if ($totalDuplicates === 1) {
                $formattedProducts = $duplicateNames[0];
            } elseif ($totalDuplicates === 2) {
                $formattedProducts = "{$duplicateNames[0]} & {$duplicateNames[1]}";
            } else {
                $remaining = $totalDuplicates - 2;
                $formattedProducts = "{$duplicateNames[0]}, {$duplicateNames[1]} & {$remaining} more";
            }

            $message = "Duplicate products are not allowed: {$formattedProducts}.";

            return response()->json([
                'success' => false,
                'message' => $message,
                'errors' => [
                    'order_details' => [$message],
                ],
            ], 422);
        }

        // Block products sent without a valid unit (unit_id = 0 / empty)
        $missingUnitError = $this->validateMissingUnits($orderDetails);
        if ($missingUnitError !== null) {
            return response()->json([
                'success' => false,
                'message' => $missingUnitError['message'],
                'errors' => [
                    'order_details' => $missingUnitError['details'],
                ],
            ], 422);
        }

        // Block units that are marked as "manufacturing only" (not orderable)
        $manufacturingOnlyError = $this->validateManufacturingOnlyUnits($orderDetails);
        if ($manufacturingOnlyError !== null) {
            return response()->json([
                'success' => false,
                'message' => $manufacturingOnlyError['message'],
                'errors' => [
                    'order_details' => $manufacturingOnlyError['details'],
                ],
            ], 422);
        }

        try {
            DB::beginTransaction();

            $user = auth()->user();
            $managedBranch = $user->getManagedAdditionalBranch();
            $isDefaultStoreKeeper = $user->isDefaultStoreManager();
            $chefAssistantBranch = $user->getChefAssistantManufacturingBranch();
            $isChefAssistant = $chefAssistantBranch !== null;

            // Branch Priority:
            // 1) Chef Assistant -> Manufacturing branch
            // 2) Branch / Store Manager -> Direct branch
            // 3) Other users -> Managed branch, then primary branch
            if ($isChefAssistant) {
                $effectiveBranch = $chefAssistantBranch;
            } elseif (isBranchManager() || $isDefaultStoreKeeper) {
                $effectiveBranch = $user->branch;
            } else {
                $effectiveBranch = $managedBranch ?? $user->branch;
            }
            $branchId = $effectiveBranch?->id;

            if (!$branchId) {
                throw new \Exception('You cannot create an order because you are not associated with any branch.');
            }

            // Check if user is a manager or chef assistant.
            // If yes: Order is created directly (no approval needed).
            $isEffectiveManager = isBranchManager() || $isDefaultStoreKeeper || $managedBranch !== null || $isChefAssistant;
            $customerId = $isEffectiveManager
                ? $user->id
                : (isBranchUser() ? $user->owner?->id : null);

            if (!$customerId) {
                throw new \Exception('You cannot create an order because you are not a manager or authorized branch user.');
            }

            // Only look for pending TYPE_NORMAL orders to avoid mixing with manufacturing orders
            $pendingOrderId = $user->canSendOrderDirectlyToStore()
                ? 0
                : (Order::where('status', Order::PENDING_APPROVAL)
                    ->where('branch_id', $branchId)
                    ->where('type', Order::TYPE_NORMAL)
                    ->where('active', 1)
                    ->value('id') ?? 0);

            $orderStatus = $this->resolveInitialOrderStatus($user, $isEffectiveManager);



            $allOrderDetails = $request->input('order_details');
            $notes = $request->input('notes');
            $description = $request->input('description');


            // Array to hold IDs of manufactured products.
            $allManufacturingBranches = Branch::active()
                ->withoutGlobalScopes()
                ->centralKitchens()
                ->with('categories:id')
                ->get(['id', 'name', 'store_id']);

            $manufacturedProductIds = [];
            // Loop through each manufacturing branch to handle orders related to manufacturing products.
            foreach ($allManufacturingBranches as $branch) {
                // Get categories for the current branch.
                $categories = $branch->categories->pluck('id')->toArray();
                // Filter order details based on whether they belong to a manufacturing category.
                $productsForThisBranch = collect($allOrderDetails)->filter(function ($item) use ($categories, $branch, $user) {
                    $product = Product::find($item['product_id']);
                    $userBranchIds = $user->all_branch_ids;
                    $isForbidden = auth()->check() &&
                        in_array($branch->id, $userBranchIds) &&
                        in_array($product->category_id, $categories);
                    if ($isForbidden) {
                        throw new Exception("You cannot request the product ({$product->name}-{$product->id}) because it belongs to a manufacturing category assigned to your own branch.");
                    }
                    return $product && in_array($product->category_id, $categories);
                })->values()->all();


                // If there are any products for this branch, create a manufacturing order.
                if (count($productsForThisBranch) > 0) {
                    $ids = $this->storeManufacturingOrderDetails(
                        $productsForThisBranch,
                        $isEffectiveManager,
                        $orderStatus,
                        $customerId,
                        $effectiveBranch,
                        $branch,
                        $notes,
                        $description
                    );
                    $manufacturedProductIds = array_merge($manufacturedProductIds, $ids);
                }
            }

            // Filter out the manufactured products from the normal order details.
            $normalOrderDetails = collect($allOrderDetails)->reject(function ($item) use ($manufacturedProductIds) {
                return in_array($item['product_id'], $manufacturedProductIds);
            })->values()->all();

            // If there is a pending order, update it; otherwise, create a new order.
            if ($pendingOrderId > 0) {
                $order = Order::find($pendingOrderId);
                $order->update(['updated_by' => auth()->id()]);
                $orderId = $pendingOrderId;
                $orderStatus = $order->status; // Could be PENDING_APPROVAL or ORDERED
            } else {

                $order = Order::create([
                    'status' => $orderStatus,
                    'customer_id' => $customerId,
                    'branch_id' => $effectiveBranch?->id,
                    'type' => Order::TYPE_NORMAL,
                    'notes' => $notes,
                    'description' => $description,
                    'store_id' => $effectiveBranch?->valid_store_id,
                ]);

                $orderId = $order->id;
            }

            // Process the normal order details: update existing items or create new ones.
            foreach ($normalOrderDetails as $detail) {
                if ($pendingOrderId > 0) {
                    $existingDifferentUnit = OrderDetails::where('order_id', $orderId)
                        ->where('product_id', $detail['product_id'])
                        ->where('unit_id', '!=', $detail['unit_id'])
                        ->first();

                    if ($existingDifferentUnit) {
                        $productName = Product::withTrashed()->find($detail['product_id'])?->name;
                        $productLabel = $productName ? "Product '{$productName}'" : "Product #{$detail['product_id']}";
                        throw new Exception("{$productLabel} already exists in pending order with a different unit.");
                    }
                }

                $existingDetail = OrderDetails::where([
                    ['order_id', '=', $orderId],
                    ['product_id', '=', $detail['product_id']],
                    ['unit_id', '=', $detail['unit_id']],
                ])->first();

                if ($existingDetail) {
                    // Update quantity and price for existing item.
                    $newQuantity = $existingDetail->quantity + $detail['quantity'];
                    $existingDetail->update([
                        'quantity' => $newQuantity,
                        'available_quantity' => $newQuantity,
                        'price' => getUnitPrice($detail['product_id'], $detail['unit_id']),
                    ]);
                } else {
                    // Insert a new order detail.
                    $detail['order_id'] = $orderId;
                    $detail['price'] = getUnitPrice($detail['product_id'], $detail['unit_id']);
                    $detail['package_size'] = getUnitPricePackageSize($detail['product_id'], $detail['unit_id']);
                    OrderDetails::create($detail);
                }
            }
            // Success message depending on whether it's a new order or adding to an existing one.
            $message = $pendingOrderId > 0
                ? 'Products added to pending approval order #' . $pendingOrderId
                : 'New order created successfully';

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => $message,
                'order' => $order,
            ], 200);
        } catch (Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Reject order lines that were sent without a unit (unit_id = 0 / null / missing).
     * This usually means the product has no units configured for orders.
     *
     * @return array{message: string, details: array<int, string>}|null
     */
    private function validateMissingUnits(array $orderDetails): ?array
    {
        $productIds = collect($orderDetails)
            ->filter(fn($d) => !empty($d['product_id']) && empty($d['unit_id']))
            ->pluck('product_id')
            ->unique()
            ->values()
            ->all();

        if (empty($productIds)) {
            return null;
        }

        $products = Product::withTrashed()->whereIn('id', $productIds)->pluck('name', 'id');
        $names = array_map(fn($id) => "'" . ($products[$id] ?? "#{$id}") . "'", $productIds);

        $total = count($names);
        $formatted = match (true) {
            $total === 1 => $names[0],
            $total === 2 => "{$names[0]} & {$names[1]}",
            default      => "{$names[0]}, {$names[1]} & " . ($total - 2) . ' others',
        };
        $message = "No order units for {$formatted}.";

        $details = array_map(fn($name) => "No order units for {$name}.", $names);

        return ['message' => $message, 'details' => $details];
    }

    /**
     * Check the requested product/unit pairs and reject any unit whose
     * usage scope is "manufacturing only".
     *
     * @return array{message: string, details: array<int, string>}|null
     */
    private function validateManufacturingOnlyUnits(array $orderDetails): ?array
    {
        $requestedPairs = collect($orderDetails)
            ->filter(fn($d) => !empty($d['product_id']) && !empty($d['unit_id']))
            ->map(fn($d) => $d['product_id'] . '-' . $d['unit_id'])
            ->unique()
            ->all();

        if (empty($requestedPairs)) {
            return null;
        }

        $productIds = collect($orderDetails)->pluck('product_id')->filter()->unique()->values();

        $blocked = UnitPrice::with([
            'product' => fn($q) => $q->withTrashed()->select('id', 'name'),
            'unit:id,name',
        ])
            ->whereIn('product_id', $productIds)
            ->where('usage_scope', UnitPrice::USAGE_MANUFACTURING_ONLY)
            ->get(['id', 'product_id', 'unit_id'])
            ->filter(fn($up) => in_array($up->product_id . '-' . $up->unit_id, $requestedPairs, true))
            ->values();

        if ($blocked->isEmpty()) {
            return null;
        }

        $labels = $blocked->map(function ($up) {
            $productName = $up->product?->name ?? "#{$up->product_id}";
            $unitName = $up->unit?->name ?? "#{$up->unit_id}";
            return "'{$productName}' ({$unitName})";
        })->all();

        $total = count($labels);
        if ($total === 1) {
            $message = "Product {$labels[0]} uses a manufacturing-only unit and cannot be ordered.";
        } else {
            $formatted = $total === 2
                ? "{$labels[0]} & {$labels[1]}"
                : "{$labels[0]}, {$labels[1]} & " . ($total - 2) . ' more';
            $message = "Products {$formatted} use manufacturing-only units and cannot be ordered.";
        }

        $details = array_map(
            fn($label) => "Product {$label} uses a manufacturing-only unit and cannot be ordered.",
            $labels
        );

        return ['message' => $message, 'details' => $details];
    }

    /**
     * Find or create a manufacturing order for a specific manufacturing branch,
     * and save/merge the order details into it.
     * If a pending manufacturing order already exists for the same branch, merge into it.
     */
    private function storeManufacturingOrderDetails(
        array $productsForBranch,
        bool $isEffectiveManager,
        string $orderStatus,
        ?int $customerId,
        ?Branch $effectiveBranch,
        Branch $manufacturingBranch,
        ?string $notes,
        ?string $description
    ): array {
        $manufacturedProductIds = [];

        // Check for existing pending manufacturing order for this specific manufacturing branch
        $manufacturingOrder = auth()->user()?->canSendOrderDirectlyToStore()
            ? null
            : Order::where('status', Order::PENDING_APPROVAL)
                ->where('branch_id', $effectiveBranch?->id)
                ->where('store_id', $manufacturingBranch->store_id)
                ->where('type', Order::TYPE_MANUFACTURING)
                ->where('active', 1)
                ->first();

        if ($manufacturingOrder) {
            $manufacturingOrder->update(['updated_by' => auth()->id()]);
        } else {
            $manufacturingOrder = Order::create([
                'status' => $orderStatus,
                'customer_id' => $customerId,
                'branch_id' => $effectiveBranch?->id,
                'store_id' => $manufacturingBranch->store_id,
                'type' => Order::TYPE_MANUFACTURING,
                'notes' => $notes,
                'description' => $description,
            ]);
        }

        // Save or merge order details
        foreach ($productsForBranch as $productDetail) {
            $existingDifferentUnit = OrderDetails::where('order_id', $manufacturingOrder->id)
                ->where('product_id', $productDetail['product_id'])
                ->where('unit_id', '!=', $productDetail['unit_id'])
                ->first();

            if ($existingDifferentUnit) {
                $productName = Product::withTrashed()->find($productDetail['product_id'])?->name;
                $productLabel = $productName ? "Product '{$productName}'" : "Product #{$productDetail['product_id']}";
                throw new Exception("{$productLabel} already exists in pending manufacturing order with a different unit.");
            }

            $existingDetail = OrderDetails::where([
                ['order_id', '=', $manufacturingOrder->id],
                ['product_id', '=', $productDetail['product_id']],
                ['unit_id', '=', $productDetail['unit_id']],
            ])->first();

            if ($existingDetail) {
                $newQty = $existingDetail->quantity + $productDetail['quantity'];
                $existingDetail->update([
                    'quantity' => $newQty,
                    'available_quantity' => $newQty,
                    'price' => getUnitPrice($productDetail['product_id'], $productDetail['unit_id']),
                ]);
            } else {
                $productDetail['price'] = getUnitPrice($productDetail['product_id'], $productDetail['unit_id']);
                $productDetail['order_id'] = $manufacturingOrder->id;
                OrderDetails::create($productDetail);
            }

            $manufacturedProductIds[] = $productDetail['product_id'];
        }

        return $manufacturedProductIds;
    }

    /**
     * Resolve initial order status based on manager privileges or user's direct-to-store permission.
     */
    private function resolveInitialOrderStatus(User $user, bool $isEffectiveManager): string
    {
        return ($isEffectiveManager || $user->canSendOrderDirectlyToStore())
            ? Order::ORDERED
            : Order::PENDING_APPROVAL;
    }


    public function storeWithUnitPricing($request)
    {
        try {
            DB::beginTransaction();
            // to get current user role
            $currnetRole = getCurrentRole();
            if (!isset($currnetRole)) {
                return response()->json([
                    'success' => false,
                    'message' => 'you dont have any role',
                ], 500);
            }
            $pendingOrderId = 0;
            $message = '';
            $isChefAssistant = auth()->user()->isChefAssistantInManufacturingBranch();
            $chefAssistantBranch = auth()->user()->getChefAssistantManufacturingBranch();

            if ($isChefAssistant) {
                $branchId = $chefAssistantBranch?->id;
                $customerId = auth()->user()->id;
                $orderStatus = Order::ORDERED;
            } else if ($currnetRole == 7) {
                $branchId = auth()->user()?->branch?->id;
                $customerId = auth()->user()->id;
                if (!isset($branchId)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'You are not manager of any branch',
                    ], 500);
                }
                $orderStatus = Order::ORDERED;
            } else if ($currnetRole == 8) {
                $orderStatus = Order::PENDING_APPROVAL;
                $branchId = auth()->user()->owner->branch->id;
                $customerId = auth()->user()->owner->id;
            }
            $pendingOrderId  = ($isChefAssistant || $currnetRole == 7) ? 0 : checkIfUserHasPendingForApprovalOrder($branchId);

            // Map order data from request body
            $orderData = [
                'status' => $orderStatus,
                'customer_id' => $customerId,
                'branch_id' => $branchId,
                'notes' => $request->input('notes'),
                'description' => $request->input('description'),
            ];

            // Create new order
            if ($pendingOrderId > 0) {
                $orderId = $pendingOrderId;
                Order::find($orderId)->update([
                    'updated_by' => auth()->user()->id,
                ]);
                $message = 'Your order has been submited on pending approval order no ' . $orderId;
            } else {
                $order = Order::create($orderData);
                $orderId = $order->id;
                $order->store_id = $branch->valid_store_id;
                $message = 'done successfully';
            }

            // Map order details data from request body
            $orderDetailsData = [];
            foreach ($request->input('order_details') as $orderDetail) {

                if ($pendingOrderId) {
                    $existOrderDetail = OrderDetails::where(
                        'order_id',
                        $pendingOrderId
                    )->where(
                        'product_id',
                        $orderDetail['product_id']
                    )->where(
                        'unit_id',
                        $orderDetail['unit_id']
                    )->first();
                    if ($existOrderDetail) {
                        $newQuantity = $existOrderDetail->quantity + $orderDetail['quantity'];
                        $existOrderDetail->update([
                            'updated_by' => auth()->user()->id,
                            'quantity' => $newQuantity,
                            'available_quantity' => $newQuantity,
                            'price' =>
                            getUnitPrice($orderDetail['product_id'], $orderDetail['unit_id']),
                        ]);
                        continue;
                    }
                }
                $orderDetailsData[] = [
                    'order_id' => $orderId,
                    'product_id' => $orderDetail['product_id'],
                    'unit_id' => $orderDetail['unit_id'],
                    'orderd_product_id' => $orderDetail['product_id'],
                    'ordered_unit_id' => $orderDetail['unit_id'],
                    'quantity' => $orderDetail['quantity'],
                    'available_quantity' => $orderDetail['quantity'],
                    'created_by' => auth()->user()->id,
                    'price' => (getUnitPrice($orderDetail['product_id'], $orderDetail['unit_id'])),
                    'package_size' => UnitPrice::where('product_id', $orderDetail['product_id'])
                        ->where('unit_id', $orderDetail['unit_id'])->value('package_size'),
                ];
            }
            if (count($orderDetailsData) > 0) {
                OrderDetails::insert($orderDetailsData);
            }

            //to calculate the total of order when store it
            $totalPrice = array_reduce($orderDetailsData, function ($carry, $item) {
                return $carry + $item['price'];
            }, 0);
            Order::find($orderId)->update(['total' => $totalPrice]);
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => $message,
                // 'order' => $order->where('id',$orderId)->with('orderDetails')->get(),
                'order' => Order::find($orderId),
            ], 200);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }
    public function update($request, $id)
    {
        try {
            // Start a database transaction
            DB::beginTransaction();

            if (empty(auth()->user()->managed_stores_ids) && isStoreManager()) {
                return response()->json([
                    'success' => false,
                    'orderId' => null,
                    'message' => "You Are not a Store Keeper",
                ], 500);
            }


            // $branchId = auth()->user()->managedStores->first()->id;
            try {
                // Find the order by the given ID or throw a ModelNotFoundException
                $order = Order::lockForUpdate()->findOrFail($id);
            } catch (ModelNotFoundException $e) {
                // Roll back the transaction and return an error response if the order is not found
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'orderId' => null,
                    'message' => "Order not found with $id id",
                ], 404);
            }

            // If order is already delivered or cancelled, do not allow modifying or re-submitting status
            if (
                in_array($order->status, [Order::DELEVIRED, Order::CANCELLED], true)
                && $request->has('status')
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'orderId' => $order->id,
                    'message' => 'Delivered or cancelled orders cannot be modified.',
                ], 422);
            }

            // If order is "pending approval", only allow approving to "ordered" or cancelling
            if (
                $order->status === Order::PENDING_APPROVAL
                && $request->has('status')
            ) {
                if (!in_array($request->status, [Order::ORDERED, Order::CANCELLED], true)) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'orderId' => $order->id,
                        'message' => 'Pending approval orders can only be approved or cancelled.',
                    ], 422);
                }

                if ($request->status === Order::ORDERED && !auth()->user()->canApproveOrder($order)) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'orderId' => $order->id,
                        'message' => 'Only the branch manager is authorized to approve this order.',
                    ], 403);
                }
            }

            // Do not allow changing other statuses back to "ordered"
            if (
                $request->has('status')
                && $request->status === Order::ORDERED
                && !in_array($order->status, [Order::PENDING_APPROVAL, Order::ORDERED], true)
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'orderId' => $order->id,
                    'message' => 'Orders cannot be changed back to ordered.',
                ], 422);
            }

            // If order is "ready for delivery", validate allowed transitions
            if (
                $order->status === Order::READY_FOR_DELEVIRY
                && $request->has('status')
            ) {
                $allowedNext = isInTransitOrderEnabled()
                    ? [Order::IN_TRANSIT]
                    : [Order::DELEVIRED];

                if (!in_array($request->status, $allowedNext, true)) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'orderId' => $order->id,
                        'message' => 'Ready for delivery orders can only be changed to ' . implode(' or ', $allowedNext) . '.',
                    ], 422);
                }
            }

            // Only authorized manufacturing branch staff or default storekeepers can mark order as ready for delivery
            // if (
            //     $request->has('status')
            //     && $request->status === Order::READY_FOR_DELEVIRY
            //     && !auth()->user()->canReadyForDelivery($order)
            // ) {
            //     DB::rollBack();

            //     return response()->json([
            //         'success' => false,
            //         'orderId' => $order->id,
            //         'message' => 'Unauthorized to mark order as ready for delivery.',
            //     ], 403);
            // }

            // Only drivers (and super admins) are authorized to transition order to in_transit
            if (
                $request->has('status')
                && $request->status === Order::IN_TRANSIT
                && !auth()->user()->canInTransitOrder($order)
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'orderId' => $order->id,
                    'message' => 'Only drivers are authorized to change order status to in transit.',
                ], 403);
            }

            // Do not allow transitioning from ready for delivery to in transit if incoming inventory transactions exist
            if (
                $order->status === Order::READY_FOR_DELEVIRY
                && $request->has('status')
                && $request->status === Order::IN_TRANSIT
            ) {
                $hasInboundTransaction = InventoryTransaction::where('transactionable_type', Order::class)
                    ->where('transactionable_id', $order->id)
                    ->where('movement_type', InventoryTransaction::MOVEMENT_IN)
                    ->exists();

                if ($hasInboundTransaction) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'orderId' => $order->id,
                        'message' => 'Cannot change order status to in transit because inbound inventory transactions already exist for this order.',
                    ], 422);
                }
            }

            // If order is "in transit", only allow changing to "delivered"
            if (
                $order->status === Order::IN_TRANSIT
                && $request->has('status')
                && $request->status !== Order::DELEVIRED
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'orderId' => $order->id,
                    'message' => 'In transit orders can only be changed to delivered.',
                ], 422);
            }

            // Only orders that are "ready for delivery" or "in transit" can be changed to "delivered"
            if (
                $request->has('status')
                && $request->status === Order::DELEVIRED
                && !in_array($order->status, [Order::READY_FOR_DELEVIRY, Order::IN_TRANSIT], true)
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'orderId' => $order->id,
                    'message' => 'Orders can only be changed to delivered from ready for delivery or in transit.',
                ], 422);
            }

            // Only the branch manager owning the order or direct branch user (and super admins) are authorized to transition order to delivered
            if (
                $request->has('status')
                && $request->status === Order::DELEVIRED
                && !auth()->user()->canDeliverOrder($order)
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'orderId' => $order->id,
                    'message' => 'Only branch manager or branch staff can confirm delivery.',
                ], 403);
            }

            $allowedStatuses = [
                Order::PROCESSING,
                Order::READY_FOR_DELEVIRY,
                Order::DELEVIRED,
                Order::ORDERED,
                Order::CANCELLED,
            ];
            if (isInTransitOrderEnabled() || $order->status === Order::IN_TRANSIT) {
                $allowedStatuses[] = Order::IN_TRANSIT;
            }

            // Validate the request data
            $validatedData = $request->validate([
                'status' => [
                    'string',
                    Rule::in($allowedStatuses),
                ],
                'notes' => 'string',
                'full_quantity' => 'boolean',
                'active' => 'boolean',
            ]);
            $order->updated_by = auth()->user()->id;
            // Fill the order with the validated data and save it to the database

            if (in_array($request->status, [Order::READY_FOR_DELEVIRY, Order::IN_TRANSIT]) && empty($order->transfer_date)) {
                $order->transfer_date = now();
            }
            $order->fill($validatedData)->save();

            // Commit the transaction
            DB::commit();

            // Return a success response with the updated order information
            return [
                'success' => true,
                'orderId' => $order->id,
                'message' => 'done successfully',
            ];
        } catch (Exception $e) {
            // Roll back the transaction in case of an error
            DB::rollBack();

            // Handle the exception and return an error response
            return response()->json([
                'success' => false,
                'orderId' => $order->id,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function export($id)
    {
        $order = Order::find($id);
        $order_branch = Branch::find($order->branch_id)->name;
        $order_status = $order->status;
        $file_name = __('lang.order-no-') . $id;
        if (in_array($order_status, [Order::READY_FOR_DELEVIRY, Order::IN_TRANSIT, Order::DELEVIRED])) {
            $file_name = __('lang.transfer-no-') . $id . ' - ' . $order->transfer_date;
        }
        return Excel::download(new OrdersExport($id), $order_branch . ' - ' . $file_name . '.xlsx');
    }
    public function exportTransfer($id)
    {
        return Excel::download(new OrdersExport($id), 'transfer-no-' . $id . '.xlsx');
    }
}
