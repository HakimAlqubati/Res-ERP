<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\StockAdjustmentDetail;
use App\Models\StockInventory;
use App\Models\Store;
use App\Models\Unit;
use App\Models\User;
use App\Validators\Inventory\StockInventoryRollbackValidator;
use Exception;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class StockInventoryRollbackValidatorTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function createTestFixtures(): array
    {
        $suffix = substr(md5(uniqid('rollback_test_', true)), 0, 8);

        $user = User::query()->first() ?? User::create([
            'name'     => "Tester {$suffix}",
            'email'    => "tester_{$suffix}@example.com",
            'password' => bcrypt('secret123'),
            'active'   => 1,
            'gender'   => 1,
        ]);

        $this->actingAs($user);

        $store = Store::create([
            'name'   => "Rollback Test Store {$suffix}",
            'active' => true,
        ]);

        $otherStore = Store::create([
            'name'   => "Other Store {$suffix}",
            'active' => true,
        ]);

        $unit = Unit::query()->first() ?? Unit::create([
            'name'   => "Carton {$suffix}",
            'code'   => "CTN{$suffix}",
            'active' => true,
        ]);

        $category = Category::query()->first() ?? Category::create([
            'name'   => "Cat {$suffix}",
            'active' => true,
        ]);

        $product = Product::create([
            'name'        => "Rollback Product {$suffix}",
            'code'        => "RBP-{$suffix}",
            'category_id' => $category->id,
            'active'      => 1,
        ]);

        $otherProduct = Product::create([
            'name'        => "Other Product {$suffix}",
            'code'        => "OTP-{$suffix}",
            'category_id' => $category->id,
            'active'      => 1,
        ]);

        return compact('user', 'store', 'otherStore', 'unit', 'product', 'otherProduct');
    }

    private function createFinalizedIncreaseStocktake(array $fixtures, float $initialQty = 9, float $increaseQty = 1): array
    {
        $initialInbound = InventoryTransaction::withoutEvents(function () use ($fixtures, $initialQty) {
            return InventoryTransaction::create([
                'product_id'           => $fixtures['product']->id,
                'movement_type'        => InventoryTransaction::MOVEMENT_IN,
                'quantity'             => $initialQty,
                'unit_id'              => $fixtures['unit']->id,
                'package_size'         => 1,
                'price'                => 10,
                'movement_date'        => now()->subDay(),
                'transaction_date'     => now()->subDay(),
                'store_id'             => $fixtures['store']->id,
                'notes'                => 'Initial stock batch (9 cartons)',
                'transactionable_id'   => 1,
                'transactionable_type' => 'TestInitialBatch',
            ]);
        });

        $inventory = StockInventory::withoutEvents(function () use ($fixtures) {
            return StockInventory::create([
                'inventory_date'      => now()->toDateString(),
                'store_id'            => $fixtures['store']->id,
                'responsible_user_id' => $fixtures['user']->id,
                'finalized'           => true,
                'created_by'          => $fixtures['user']->id,
            ]);
        });

        $adjustment = StockAdjustmentDetail::create([
            'product_id'      => $fixtures['product']->id,
            'unit_id'         => $fixtures['unit']->id,
            'quantity'        => $increaseQty,
            'package_size'    => 1,
            'notes'           => 'Test stocktake increase adjustment',
            'store_id'        => $fixtures['store']->id,
            'adjustment_type' => StockAdjustmentDetail::ADJUSTMENT_TYPE_INCREASE,
            'created_by'      => $fixtures['user']->id,
            'adjustment_date' => now(),
            'source_id'       => $inventory->id,
            'source_type'     => StockInventory::class,
        ]);

        $stocktakeInbound = InventoryTransaction::withoutEvents(function () use ($fixtures, $adjustment, $increaseQty) {
            return InventoryTransaction::create([
                'product_id'           => $fixtures['product']->id,
                'movement_type'        => InventoryTransaction::MOVEMENT_IN,
                'quantity'             => $increaseQty,
                'unit_id'              => $fixtures['unit']->id,
                'package_size'         => 1,
                'price'                => 10,
                'movement_date'        => now(),
                'transaction_date'     => now(),
                'store_id'             => $fixtures['store']->id,
                'notes'                => 'Stocktake increase (+1 carton)',
                'transactionable_id'   => $adjustment->id,
                'transactionable_type' => StockAdjustmentDetail::class,
            ]);
        });

        return compact('initialInbound', 'inventory', 'adjustment', 'stocktakeInbound');
    }

    public function test_blocks_rollback_when_subsequent_outbound_consumes_only_previous_batch(): void
    {
        $fixtures = $this->createTestFixtures();
        $setup = $this->createFinalizedIncreaseStocktake($fixtures, 9, 1);

        // Simulate FIFO outbound of 9 cartons (or fewer) from the OLD batch (initialInbound)
        InventoryTransaction::withoutEvents(function () use ($fixtures, $setup) {
            InventoryTransaction::create([
                'product_id'            => $fixtures['product']->id,
                'movement_type'         => InventoryTransaction::MOVEMENT_OUT,
                'quantity'              => 9,
                'unit_id'               => $fixtures['unit']->id,
                'package_size'          => 1,
                'price'                 => 10,
                'movement_date'         => now(),
                'transaction_date'      => now(),
                'store_id'              => $fixtures['store']->id,
                'source_transaction_id' => $setup['initialInbound']->id,
                'transactionable_id'    => 100,
                'transactionable_type'  => 'TestOutbound',
            ]);
        });

        $this->assertTrue($setup['inventory']->hasOutboundTransactions());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage($fixtures['product']->code);

        StockInventoryRollbackValidator::validate($setup['inventory']);
    }

    public function test_blocks_rollback_when_subsequent_outbound_consumes_stocktake_batch(): void
    {
        $fixtures = $this->createTestFixtures();
        $setup = $this->createFinalizedIncreaseStocktake($fixtures, 9, 1);

        // Simulate outbound consuming directly from the stocktake's added batch
        InventoryTransaction::withoutEvents(function () use ($fixtures, $setup) {
            InventoryTransaction::create([
                'product_id'            => $fixtures['product']->id,
                'movement_type'         => InventoryTransaction::MOVEMENT_OUT,
                'quantity'              => 1,
                'unit_id'               => $fixtures['unit']->id,
                'package_size'          => 1,
                'price'                 => 10,
                'movement_date'         => now(),
                'transaction_date'      => now(),
                'store_id'              => $fixtures['store']->id,
                'source_transaction_id' => $setup['stocktakeInbound']->id,
                'transactionable_id'    => 101,
                'transactionable_type'  => 'TestOutbound',
            ]);
        });

        $this->expectException(Exception::class);

        StockInventoryRollbackValidator::validate($setup['inventory']);
    }

    public function test_allows_rollback_when_no_outbound_movements_occur_after_stocktake(): void
    {
        $fixtures = $this->createTestFixtures();
        $setup = $this->createFinalizedIncreaseStocktake($fixtures, 9, 1);

        $this->assertFalse($setup['inventory']->hasOutboundTransactions());

        StockInventoryRollbackValidator::validate($setup['inventory']);
        $this->assertTrue(true);
    }

    public function test_allows_rollback_when_subsequent_outbound_is_soft_deleted(): void
    {
        $fixtures = $this->createTestFixtures();
        $setup = $this->createFinalizedIncreaseStocktake($fixtures, 9, 1);

        $outbound = InventoryTransaction::withoutEvents(function () use ($fixtures, $setup) {
            return InventoryTransaction::create([
                'product_id'            => $fixtures['product']->id,
                'movement_type'         => InventoryTransaction::MOVEMENT_OUT,
                'quantity'              => 5,
                'unit_id'               => $fixtures['unit']->id,
                'package_size'          => 1,
                'price'                 => 10,
                'movement_date'         => now(),
                'transaction_date'      => now(),
                'store_id'              => $fixtures['store']->id,
                'source_transaction_id' => $setup['initialInbound']->id,
                'transactionable_id'    => 102,
                'transactionable_type'  => 'TestOutbound',
            ]);
        });

        $outbound->delete();

        $this->assertFalse($setup['inventory']->hasOutboundTransactions());

        StockInventoryRollbackValidator::validate($setup['inventory']);
        $this->assertTrue(true);
    }

    public function test_allows_rollback_when_subsequent_outbound_is_for_different_store_or_product(): void
    {
        $fixtures = $this->createTestFixtures();
        $setup = $this->createFinalizedIncreaseStocktake($fixtures, 9, 1);

        InventoryTransaction::withoutEvents(function () use ($fixtures) {
            // Different store, same product
            InventoryTransaction::create([
                'product_id'           => $fixtures['product']->id,
                'movement_type'        => InventoryTransaction::MOVEMENT_OUT,
                'quantity'             => 3,
                'unit_id'              => $fixtures['unit']->id,
                'package_size'         => 1,
                'price'                => 10,
                'movement_date'        => now(),
                'transaction_date'     => now(),
                'store_id'             => $fixtures['otherStore']->id,
                'transactionable_id'   => 103,
                'transactionable_type' => 'TestOutbound',
            ]);

            // Same store, different product
            InventoryTransaction::create([
                'product_id'           => $fixtures['otherProduct']->id,
                'movement_type'        => InventoryTransaction::MOVEMENT_OUT,
                'quantity'             => 3,
                'unit_id'              => $fixtures['unit']->id,
                'package_size'         => 1,
                'price'                => 10,
                'movement_date'        => now(),
                'transaction_date'     => now(),
                'store_id'             => $fixtures['store']->id,
                'transactionable_id'   => 104,
                'transactionable_type' => 'TestOutbound',
            ]);
        });

        $this->assertFalse($setup['inventory']->hasOutboundTransactions());

        StockInventoryRollbackValidator::validate($setup['inventory']);
        $this->assertTrue(true);
    }

    public function test_blocks_rollback_when_subsequent_outbound_has_null_transactionable(): void
    {
        $fixtures = $this->createTestFixtures();
        $setup = $this->createFinalizedIncreaseStocktake($fixtures, 9, 1);

        InventoryTransaction::withoutEvents(function () use ($fixtures, $setup) {
            InventoryTransaction::create([
                'product_id'            => $fixtures['product']->id,
                'movement_type'         => InventoryTransaction::MOVEMENT_OUT,
                'quantity'              => 2,
                'unit_id'               => $fixtures['unit']->id,
                'package_size'          => 1,
                'price'                 => 10,
                'movement_date'         => now(),
                'transaction_date'      => now(),
                'store_id'              => $fixtures['store']->id,
                'source_transaction_id' => $setup['initialInbound']->id,
                'transactionable_id'    => null,
                'transactionable_type'  => null,
            ]);
        });

        $this->assertTrue($setup['inventory']->hasOutboundTransactions());

        $this->expectException(Exception::class);

        StockInventoryRollbackValidator::validate($setup['inventory']);
    }
}
