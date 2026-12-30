<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\InventoryTransaction;
use App\Models\UnitPrice;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class InventoryBalanceService
{
    /**
     * جلب رصيد المخزون الحالي للمنتج في المخزن بوحدة الأساس (القطع).
     */
    public function getCurrentBaseBalance(int $productId, int $storeId, ?string $upToMovementDate = null): float
    {
        $query = DB::table('inventory_transactions')
            ->where('product_id', $productId)
            ->where('store_id', $storeId)
            ->whereNull('deleted_at');

        if ($upToMovementDate !== null) {
            $query->where('movement_date', '<=', $upToMovementDate);
        }

        return (float) $query
            ->selectRaw("COALESCE(SUM(
                CASE 
                    WHEN movement_type = 'in' THEN (quantity * COALESCE(NULLIF(package_size, 0), 1))
                    WHEN movement_type = 'out' THEN -(quantity * COALESCE(NULLIF(package_size, 0), 1))
                    ELSE 0 
                END
            ), 0) as balance")
            ->value('balance');
    }

    /**
     * حساب الرصيد المتبقي (remaining_quantity) لحركة مخزنية معينة بوحدة الحركة نفسها.
     *
     * يتم استدعاؤها أثناء حدث creating قبل حفظ السجل في قاعدة البيانات،
     * مما يوفر أداءً فائقاً بصفر استعلامات UPDATE إضافية.
     */
    public function calculateRemainingForTransaction(InventoryTransaction $transaction): float
    {
        $productId = (int) $transaction->product_id;
        $storeId   = (int) $transaction->store_id;

        if (! $productId || ! $storeId) {
            return 0.0;
        }

        $packageSize = max((float) ($transaction->package_size ?: 1), 0.000001);
        $quantity    = (float) $transaction->quantity;
        $movementType = strtolower((string) $transaction->movement_type);
        $upToMovementDate = $transaction->movement_date
            ? Carbon::parse($transaction->movement_date)->toDateTimeString()
            : null;

        // الرصيد بوحدة الأساس حتى تاريخ هذه الحركة (قبل إدراجها)
        $currentBaseBalance = $this->getCurrentBaseBalance($productId, $storeId, $upToMovementDate);

        // كمية الحركة الحالية بوحدة الأساس
        $txBaseQty = $quantity * $packageSize;

        // حساب الرصيد الجديد بوحدة الأساس
        if ($movementType === InventoryTransaction::MOVEMENT_IN) {
            $newBaseBalance = $currentBaseBalance + $txBaseQty;
        } elseif ($movementType === InventoryTransaction::MOVEMENT_OUT) {
            $newBaseBalance = $currentBaseBalance - $txBaseQty;
        } else {
            $newBaseBalance = $currentBaseBalance;
        }

        // تحويل الرصيد الجديد إلى وحدة الحركة الحالية
        return $this->convertBaseBalanceToUnit($newBaseBalance, $packageSize);
    }

    /**
     * جلب الرصيد بوحدة الأساس لمجموعة أصناف في مخزن محدد حتى نهاية يوم تاريخ الجرد،
     * اعتماداً مباشرةً على حقل remaining_quantity لآخر حركة غير محذوفة في inventory_transactions.
     *
     * @param  int[]  $productIds
     * @return array<int, float> [product_id => base_balance]
     */
    public function getBaseBalancesAsOfDate(int $storeId, array $productIds, ?string $asOfDate = null): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $productIds),
            fn (int $id) => $id > 0
        )));

        if ($storeId <= 0 || empty($ids)) {
            return [];
        }

        $nextDayStart = ($asOfDate ? Carbon::parse($asOfDate) : now())
            ->addDay()
            ->startOfDay()
            ->toDateTimeString();

        $sql = "
            SELECT
                p.product_id,
                lt.remaining_quantity,
                lt.package_size
            FROM JSON_TABLE(?, '\$[*]' COLUMNS (product_id BIGINT UNSIGNED PATH '\$')) AS p
            JOIN LATERAL (
                SELECT remaining_quantity, package_size
                FROM inventory_transactions
                WHERE store_id = ?
                  AND deleted_at IS NULL
                  AND product_id = p.product_id
                  AND movement_date < ?
                ORDER BY movement_date DESC, id DESC
                LIMIT 1
            ) AS lt ON TRUE
        ";

        $rows = DB::select($sql, [json_encode($ids), $storeId, $nextDayStart]);

        $balances = array_fill_keys($ids, 0.0);

        foreach ($rows as $row) {
            $txPackageSize = max((float) ($row->package_size ?: 1), 0.000001);
            $baseBalance = (float) $row->remaining_quantity * $txPackageSize;
            $balances[(int) $row->product_id] = $this->normalizeFloat($baseBalance);
        }

        return $balances;
    }

    /**
     * تحويل أرصدة مجموعة منتجات إلى كافة وحداتها المرتبطة (Batch واحد).
     *
     * @return array<int, array<int, array{package_size: float, remaining_qty: float}>>
     */
    public function getUnitBalancesForProducts(
        int $storeId,
        Collection $products,
        ?string $asOfDate = null,
        string $unitRelation = 'supplyOutUnitPrices'
    ): array {
        $productIds = $products->pluck('id')->all();
        $baseBalances = $this->getBaseBalancesAsOfDate($storeId, $productIds, $asOfDate);

        $result = [];

        foreach ($products as $product) {
            $productId = (int) $product->id;
            $baseBalance = $baseBalances[$productId] ?? 0.0;
            $unitPrices = $product->{$unitRelation} ?? collect();
            $unitsMap = [];

            foreach ($unitPrices as $unitPrice) {
                $unitId = (int) $unitPrice->unit_id;
                $packageSize = $this->normalizeFloat($unitPrice->package_size ?? 0);

                $unitsMap[$unitId] = [
                    'package_size'  => $packageSize,
                    'remaining_qty' => $this->convertBaseBalanceToUnit($baseBalance, $packageSize),
                ];
            }

            $result[$productId] = $unitsMap;
        }

        return $result;
    }

    /**
     * جلب الرصيد لصنف ووحدة محددة حتى نهاية يوم تاريخ الجرد من حقل remaining_quantity.
     */
    public function getRemainingForProductUnitAsOfDate(
        int $storeId,
        int $productId,
        int $unitId,
        ?string $asOfDate = null,
        ?float $packageSize = null
    ): float {
        if ($storeId <= 0 || $productId <= 0 || $unitId <= 0) {
            return 0.0;
        }

        $pkgSize = $packageSize ?? UnitPrice::getPackageSize($productId, $unitId);
        if ($pkgSize === null || $pkgSize <= 0) {
            return 0.0;
        }

        $balances = $this->getBaseBalancesAsOfDate($storeId, [$productId], $asOfDate);
        $baseBalance = $balances[$productId] ?? 0.0;

        return $this->convertBaseBalanceToUnit($baseBalance, (float) $pkgSize);
    }

    /**
     * التحقق إن كانت توجد حركات لاحقة بعد تاريخ/معرّف معين لنفس الصنف والمخزن.
     */
    public function hasTransactionsAfter(int $productId, int $storeId, string $movementDate, int $afterId = 0): bool
    {
        return DB::table('inventory_transactions')
            ->where('product_id', $productId)
            ->where('store_id', $storeId)
            ->whereNull('deleted_at')
            ->where(function ($query) use ($movementDate, $afterId) {
                $query->where('movement_date', '>', $movementDate)
                    ->orWhere(function ($q) use ($movementDate, $afterId) {
                        $q->where('movement_date', '=', $movementDate)
                            ->where('id', '>', $afterId);
                    });
            })
            ->exists();
    }

    /**
     * إعادة حساب حقل remaining_quantity للحركات بدءاً من تاريخ معيّن وحتى الأحدث لصنف ومخزن محددين.
     */
    public function recalculateRemainingFromDate(int $productId, int $storeId, string $fromMovementDate): void
    {
        if ($productId <= 0 || $storeId <= 0) {
            return;
        }

        $fromTs = Carbon::parse($fromMovementDate)->toDateTimeString();

        $runningBaseBalance = (float) DB::table('inventory_transactions')
            ->where('product_id', $productId)
            ->where('store_id', $storeId)
            ->whereNull('deleted_at')
            ->where('movement_date', '<', $fromTs)
            ->selectRaw("COALESCE(SUM(
                CASE
                    WHEN movement_type = 'in' THEN (quantity * COALESCE(NULLIF(package_size, 0), 1))
                    WHEN movement_type = 'out' THEN -(quantity * COALESCE(NULLIF(package_size, 0), 1))
                    ELSE 0
                END
            ), 0) as balance")
            ->value('balance');

        $transactions = DB::table('inventory_transactions')
            ->where('product_id', $productId)
            ->where('store_id', $storeId)
            ->whereNull('deleted_at')
            ->where('movement_date', '>=', $fromTs)
            ->orderBy('movement_date', 'asc')
            ->orderBy('id', 'asc')
            ->get(['id', 'movement_type', 'quantity', 'package_size', 'remaining_quantity']);

        foreach ($transactions as $tx) {
            $pkgSize = max((float) ($tx->package_size ?: 1), 0.000001);
            $txBaseQty = (float) $tx->quantity * $pkgSize;
            $movementType = strtolower((string) $tx->movement_type);

            if ($movementType === InventoryTransaction::MOVEMENT_IN) {
                $runningBaseBalance += $txBaseQty;
            } elseif ($movementType === InventoryTransaction::MOVEMENT_OUT) {
                $runningBaseBalance -= $txBaseQty;
            }

            $newRemaining = $this->convertBaseBalanceToUnit($runningBaseBalance, $pkgSize);

            if (abs((float) $tx->remaining_quantity - $newRemaining) > 0.00005) {
                DB::table('inventory_transactions')
                    ->where('id', $tx->id)
                    ->update(['remaining_quantity' => $newRemaining]);
            }
        }
    }

    /**
     * تحويل رصيد بوحدة الأساس إلى وحدة محددة مع تقريب 4 خانات وتوحيد الصفر.
     */
    public function convertBaseBalanceToUnit(float $baseBalance, float $packageSize): float
    {
        if ($packageSize <= 0) {
            return 0.0;
        }

        return $this->normalizeFloat(round($baseBalance / $packageSize, 4));
    }

    private function normalizeFloat(mixed $value): float
    {
        $float = (float) $value;

        if (! is_finite($float) || $float == 0) {
            return 0.0;
        }

        return $float;
    }
}
