<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Inventory\InventoryBalanceService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class InventoryBalanceServiceAsOfDateTest extends TestCase
{
    private InventoryBalanceService $service;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
        ]);

        DB::purge('sqlite');
        DB::reconnect('sqlite');

        Schema::create('inventory_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('unit_id')->default(1);
            $table->string('movement_type', 10);
            $table->decimal('quantity', 16, 4)->default(0);
            $table->decimal('package_size', 16, 4)->default(1);
            $table->decimal('remaining_quantity', 16, 4)->default(0);
            $table->timestamp('movement_date')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('unit_prices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('package_size', 16, 4)->default(1);
            $table->string('usage_scope')->default('all');
            $table->softDeletes();
            $table->timestamps();
        });

        $this->service = new InventoryBalanceService();
    }

    public function test_it_fetches_latest_remaining_quantity_as_of_inventory_date_and_converts_units(): void
    {
        // Product 10, Store 1:
        // Aug 30: +10 boxes (pkg 12) => remaining 10 boxes (120 pcs)
        DB::table('inventory_transactions')->insert([
            'product_id' => 10,
            'store_id' => 1,
            'unit_id' => 2,
            'movement_type' => 'in',
            'quantity' => 10,
            'package_size' => 12,
            'remaining_quantity' => 10,
            'movement_date' => '2026-08-30 10:00:00',
        ]);

        // Aug 31 23:59:59: -5 boxes (pkg 12) => remaining 5 boxes (60 pcs) -- MUST be included for 2026-08-31
        DB::table('inventory_transactions')->insert([
            'product_id' => 10,
            'store_id' => 1,
            'unit_id' => 2,
            'movement_type' => 'out',
            'quantity' => 5,
            'package_size' => 12,
            'remaining_quantity' => 5,
            'movement_date' => '2026-08-31 23:59:59',
        ]);

        // Sep 01 00:00:00: -2 boxes => remaining 3 boxes (36 pcs) -- MUST be excluded for 2026-08-31
        DB::table('inventory_transactions')->insert([
            'product_id' => 10,
            'store_id' => 1,
            'unit_id' => 2,
            'movement_type' => 'out',
            'quantity' => 2,
            'package_size' => 12,
            'remaining_quantity' => 3,
            'movement_date' => '2026-09-01 00:00:00',
        ]);

        // Product 10 unit prices: piece (pkg=1), half-box (pkg=6), box (pkg=12)
        DB::table('unit_prices')->insert([
            ['product_id' => 10, 'unit_id' => 1, 'package_size' => 1, 'usage_scope' => 'all'],
            ['product_id' => 10, 'unit_id' => 3, 'package_size' => 6, 'usage_scope' => 'all'],
            ['product_id' => 10, 'unit_id' => 2, 'package_size' => 12, 'usage_scope' => 'all'],
        ]);

        $balancesAug31 = $this->service->getBaseBalancesAsOfDate(1, [10, 99], '2026-08-31');

        $this->assertSame(60.0, $balancesAug31[10]);
        $this->assertSame(0.0, $balancesAug31[99]); // No transactions -> 0

        $this->assertSame(60.0, $this->service->getRemainingForProductUnitAsOfDate(1, 10, 1, '2026-08-31'));
        $this->assertSame(10.0, $this->service->getRemainingForProductUnitAsOfDate(1, 10, 3, '2026-08-31'));
        $this->assertSame(5.0, $this->service->getRemainingForProductUnitAsOfDate(1, 10, 2, '2026-08-31'));

        // On Sep 01, balance drops to 3 boxes = 36 pcs
        $this->assertSame(36.0, $this->service->getRemainingForProductUnitAsOfDate(1, 10, 1, '2026-09-01'));
        $this->assertSame(3.0, $this->service->getRemainingForProductUnitAsOfDate(1, 10, 2, '2026-09-01'));
    }

    public function test_it_ignores_soft_deleted_transactions_and_breaks_same_timestamp_ties_by_highest_id(): void
    {
        // Two transactions at the exact same timestamp
        DB::table('inventory_transactions')->insert([
            'product_id' => 20,
            'store_id' => 1,
            'unit_id' => 1,
            'movement_type' => 'in',
            'quantity' => 10,
            'package_size' => 1,
            'remaining_quantity' => 10,
            'movement_date' => '2026-08-31 12:00:00',
        ]);

        DB::table('inventory_transactions')->insert([
            'product_id' => 20,
            'store_id' => 1,
            'unit_id' => 1,
            'movement_type' => 'out',
            'quantity' => 1,
            'package_size' => 1,
            'remaining_quantity' => 9,
            'movement_date' => '2026-08-31 12:00:00',
        ]);

        // Soft-deleted later transaction should be ignored
        DB::table('inventory_transactions')->insert([
            'product_id' => 20,
            'store_id' => 1,
            'unit_id' => 1,
            'movement_type' => 'out',
            'quantity' => 9,
            'package_size' => 1,
            'remaining_quantity' => 0,
            'movement_date' => '2026-08-31 18:00:00',
            'deleted_at' => '2026-08-31 19:00:00',
        ]);

        $balances = $this->service->getBaseBalancesAsOfDate(1, [20], '2026-08-31');
        $this->assertSame(9.0, $balances[20]);
    }

    public function test_it_preserves_negative_remaining_quantity_without_zero_clamping(): void
    {
        DB::table('inventory_transactions')->insert([
            'product_id' => 30,
            'store_id' => 1,
            'unit_id' => 1,
            'movement_type' => 'out',
            'quantity' => 5,
            'package_size' => 2,
            'remaining_quantity' => -5,
            'movement_date' => '2026-08-31 15:00:00',
        ]);

        $balances = $this->service->getBaseBalancesAsOfDate(1, [30], '2026-08-31');
        $this->assertSame(-10.0, $balances[30]);
        $this->assertSame(-5.0, $this->service->convertBaseBalanceToUnit($balances[30], 2.0));
        $this->assertSame(-10.0, $this->service->convertBaseBalanceToUnit($balances[30], 1.0));
    }

    public function test_get_unit_balances_for_products_batches_multiple_products_and_units(): void
    {
        DB::table('inventory_transactions')->insert([
            [
                'product_id' => 40,
                'store_id' => 2,
                'unit_id' => 1,
                'movement_type' => 'in',
                'quantity' => 24,
                'package_size' => 1,
                'remaining_quantity' => 24,
                'movement_date' => '2026-08-31 09:00:00',
            ],
            [
                'product_id' => 41,
                'store_id' => 2,
                'unit_id' => 2,
                'movement_type' => 'in',
                'quantity' => 3,
                'package_size' => 10,
                'remaining_quantity' => 3,
                'movement_date' => '2026-08-31 09:00:00',
            ],
        ]);

        $products = collect([
            (object) [
                'id' => 40,
                'supplyOutUnitPrices' => collect([
                    (object) ['unit_id' => 1, 'package_size' => 1],
                    (object) ['unit_id' => 2, 'package_size' => 12],
                ]),
            ],
            (object) [
                'id' => 41,
                'supplyOutUnitPrices' => collect([
                    (object) ['unit_id' => 1, 'package_size' => 1],
                    (object) ['unit_id' => 2, 'package_size' => 10],
                ]),
            ],
        ]);

        $result = $this->service->getUnitBalancesForProducts(2, $products, '2026-08-31');

        $this->assertSame(24.0, $result[40][1]['remaining_qty']);
        $this->assertSame(2.0, $result[40][2]['remaining_qty']);
        $this->assertSame(30.0, $result[41][1]['remaining_qty']);
        $this->assertSame(3.0, $result[41][2]['remaining_qty']);
    }

    public function test_recalculate_remaining_from_date_fixes_subsequent_rows_after_backdated_insert(): void
    {
        // Initial transactions: Aug 29 (+10) -> Aug 31 (-3 = 7) -> Sep 02 (-2 = 5)
        DB::table('inventory_transactions')->insert([
            [
                'product_id' => 50,
                'store_id' => 1,
                'unit_id' => 1,
                'movement_type' => 'in',
                'quantity' => 10,
                'package_size' => 1,
                'remaining_quantity' => 10,
                'movement_date' => '2026-08-29 10:00:00',
            ],
            [
                'product_id' => 50,
                'store_id' => 1,
                'unit_id' => 1,
                'movement_type' => 'out',
                'quantity' => 3,
                'package_size' => 1,
                'remaining_quantity' => 7,
                'movement_date' => '2026-08-31 10:00:00',
            ],
            [
                'product_id' => 50,
                'store_id' => 1,
                'unit_id' => 1,
                'movement_type' => 'out',
                'quantity' => 2,
                'package_size' => 1,
                'remaining_quantity' => 5,
                'movement_date' => '2026-09-02 10:00:00',
            ],
        ]);

        // Backdated insert on Aug 30 (+4)
        $backdatedId = DB::table('inventory_transactions')->insertGetId([
            'product_id' => 50,
            'store_id' => 1,
            'unit_id' => 1,
            'movement_type' => 'in',
            'quantity' => 4,
            'package_size' => 1,
            'remaining_quantity' => 14,
            'movement_date' => '2026-08-30 10:00:00',
        ]);

        $this->assertTrue($this->service->hasTransactionsAfter(50, 1, '2026-08-30 10:00:00', $backdatedId));

        $this->service->recalculateRemainingFromDate(50, 1, '2026-08-30 10:00:00');

        // Aug 31 should now be 10 + 4 - 3 = 11; Sep 02 should be 9
        $this->assertSame(11.0, $this->service->getBaseBalancesAsOfDate(1, [50], '2026-08-31')[50]);
        $this->assertSame(9.0, $this->service->getBaseBalancesAsOfDate(1, [50], '2026-09-02')[50]);
    }

    public function test_index_migration_and_stock_print_blade_compile_cleanly(): void
    {
        $migration = require base_path('database/migrations/2026_12_06_234000_add_balance_date_index_to_inventory_transactions_table.php');
        $migration->up();
        $migration->down();

        $bladePath = resource_path('views/filament/clusters/inventory-management-cluster/resources/stock-inventory-resource/pages/stock-print.blade.php');
        $compiled = Blade::compileString(file_get_contents($bladePath));

        $this->assertStringContainsString('$unitBalances', $compiled);
        $this->assertStringNotContainsString('MultiProductsInventoryService', $compiled);
    }
}
