<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\GoodsReceivedNote;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Services\Inventory\InventoryBalanceService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PurchaseInvoiceAndGrnCancellationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function resolveTestFixtures(): array
    {
        $suffix = substr(md5(uniqid('cancel_test_', true)), 0, 8);

        $user = User::query()->first() ?? User::create([
            'name'     => "Tester {$suffix}",
            'email'    => "tester_{$suffix}@example.com",
            'password' => bcrypt('secret123'),
            'active'   => 1,
            'gender'   => 1,
        ]);

        $this->actingAs($user);

        $store = Store::query()->first() ?? Store::create([
            'name'   => "Test Store {$suffix}",
            'active' => true,
        ]);

        $supplier = Supplier::query()->first() ?? Supplier::create([
            'name'         => "Test Supplier {$suffix}",
            'email'        => "supplier_{$suffix}@example.com",
            'phone_number' => '0500000000',
        ]);

        $unit = Unit::query()->first() ?? Unit::create([
            'name'   => "Piece {$suffix}",
            'code'   => "PC{$suffix}",
            'active' => true,
        ]);

        $category = Category::query()->first() ?? Category::create([
            'name'   => "Test Category {$suffix}",
            'code'   => "CAT{$suffix}",
            'active' => true,
        ]);

        $product = Product::query()->first() ?? Product::withoutEvents(function () use ($suffix, $category, $unit) {
            return Product::create([
                'name'         => "Test Product {$suffix}",
                'code'         => "PRD-{$suffix}",
                'active'       => true,
                'category_id'  => $category->id,
                'main_unit_id' => $unit->id,
            ]);
        });

        return compact('user', 'store', 'supplier', 'product', 'unit');
    }

    private function createInboundTransaction(
        string $transactionableType,
        int $transactionableId,
        array $fixtures,
        float $quantity = 10,
        float $packageSize = 2
    ): InventoryTransaction {
        return InventoryTransaction::withoutEvents(function () use (
            $transactionableType,
            $transactionableId,
            $fixtures,
            $quantity,
            $packageSize
        ) {
            return InventoryTransaction::create([
                'product_id'           => $fixtures['product']->id,
                'movement_type'        => InventoryTransaction::MOVEMENT_IN,
                'quantity'             => $quantity,
                'package_size'         => $packageSize,
                'price'                => 25,
                'unit_id'              => $fixtures['unit']->id,
                'store_id'             => $fixtures['store']->id,
                'notes'                => 'Test inbound',
                'movement_date'        => now(),
                'transaction_date'     => now(),
                'transactionable_id'   => $transactionableId,
                'transactionable_type' => $transactionableType,
            ]);
        });
    }

    public function test_cancelling_direct_purchase_invoice_returns_true_and_decreases_store_balance(): void
    {
        $fixtures = $this->resolveTestFixtures();
        $balanceService = app(InventoryBalanceService::class);
        $initialBalance = $balanceService->getCurrentBaseBalance($fixtures['product']->id, $fixtures['store']->id);

        $invoice = PurchaseInvoice::create([
            'date'        => now()->toDateString(),
            'supplier_id' => $fixtures['supplier']->id,
            'store_id'    => $fixtures['store']->id,
            'invoice_no'  => 'TEST-INV-' . uniqid(),
            'description' => 'Direct invoice test',
        ]);

        $tx = $this->createInboundTransaction(PurchaseInvoice::class, $invoice->id, $fixtures, 5, 4);

        $this->assertEquals(
            $initialBalance + 20.0,
            $balanceService->getCurrentBaseBalance($fixtures['product']->id, $fixtures['store']->id)
        );

        $result = $invoice->handleCancellation($invoice, 'Duplicate entry');

        $this->assertTrue($result['status']);
        $this->assertSame('Invoice cancelled successfully.', $result['message']);

        $invoice->refresh();
        $this->assertTrue($invoice->cancelled);
        $this->assertSame('Duplicate entry', $invoice->cancel_reason);
        $this->assertSame($fixtures['user']->id, $invoice->cancelled_by);
        $this->assertSoftDeleted('inventory_transactions', ['id' => $tx->id]);
        $this->assertEquals(
            $initialBalance,
            $balanceService->getCurrentBaseBalance($fixtures['product']->id, $fixtures['store']->id)
        );
    }

    public function test_cancelling_grn_linked_purchase_invoice_deletes_grn_inventory_and_cancels_grn(): void
    {
        $fixtures = $this->resolveTestFixtures();
        $balanceService = app(InventoryBalanceService::class);
        $initialBalance = $balanceService->getCurrentBaseBalance($fixtures['product']->id, $fixtures['store']->id);

        $invoice = PurchaseInvoice::create([
            'date'        => now()->toDateString(),
            'supplier_id' => $fixtures['supplier']->id,
            'store_id'    => $fixtures['store']->id,
            'invoice_no'  => 'TEST-GRN-INV-' . uniqid(),
            'description' => 'GRN linked invoice test',
        ]);

        $grn = GoodsReceivedNote::withoutEvents(function () use ($fixtures, $invoice) {
            return GoodsReceivedNote::create([
                'grn_date'                    => now()->toDateString(),
                'purchase_invoice_id'         => $invoice->id,
                'store_id'                    => $fixtures['store']->id,
                'supplier_id'                 => $fixtures['supplier']->id,
                'grn_number'                  => 'TEST-GRN-' . uniqid(),
                'status'                      => GoodsReceivedNote::STATUS_APPROVED,
                'is_purchase_invoice_created' => true,
                'cancelled'                   => false,
            ]);
        });

        // Inventory belongs to GRN (affect_inventory_from_grn_only = true scenario)
        $grnTx = $this->createInboundTransaction(GoodsReceivedNote::class, $grn->id, $fixtures, 6, 5);

        $this->assertEquals(
            $initialBalance + 30.0,
            $balanceService->getCurrentBaseBalance($fixtures['product']->id, $fixtures['store']->id)
        );

        $result = $invoice->handleCancellation($invoice, 'Supplier cancelled shipment');

        $this->assertTrue($result['status']);
        $this->assertSoftDeleted('inventory_transactions', ['id' => $grnTx->id]);
        $this->assertEquals(
            $initialBalance,
            $balanceService->getCurrentBaseBalance($fixtures['product']->id, $fixtures['store']->id)
        );

        $grn->refresh();
        $this->assertTrue($grn->cancelled);
        $this->assertSame(GoodsReceivedNote::STATUS_CANCELLED, $grn->status);
        $this->assertSame('Supplier cancelled shipment', $grn->cancel_reason);
        $this->assertSame($fixtures['user']->id, $grn->cancelled_by);
    }

    public function test_cancelling_grn_linked_purchase_invoice_is_blocked_if_grn_stock_was_consumed(): void
    {
        $fixtures = $this->resolveTestFixtures();

        $invoice = PurchaseInvoice::create([
            'date'        => now()->toDateString(),
            'supplier_id' => $fixtures['supplier']->id,
            'store_id'    => $fixtures['store']->id,
            'invoice_no'  => 'TEST-OUT-INV-' . uniqid(),
        ]);

        $grn = GoodsReceivedNote::withoutEvents(function () use ($fixtures, $invoice) {
            return GoodsReceivedNote::create([
                'grn_date'            => now()->toDateString(),
                'purchase_invoice_id' => $invoice->id,
                'store_id'            => $fixtures['store']->id,
                'supplier_id'         => $fixtures['supplier']->id,
                'grn_number'          => 'TEST-OUT-GRN-' . uniqid(),
                'status'              => GoodsReceivedNote::STATUS_APPROVED,
                'cancelled'           => false,
            ]);
        });

        $grnTx = $this->createInboundTransaction(GoodsReceivedNote::class, $grn->id, $fixtures, 4, 2);

        InventoryTransaction::withoutEvents(function () use ($fixtures, $grnTx) {
            InventoryTransaction::create([
                'product_id'            => $fixtures['product']->id,
                'movement_type'         => InventoryTransaction::MOVEMENT_OUT,
                'quantity'              => 1,
                'package_size'          => 2,
                'price'                 => 25,
                'unit_id'               => $fixtures['unit']->id,
                'store_id'              => $fixtures['store']->id,
                'movement_date'         => now(),
                'transaction_date'      => now(),
                'source_transaction_id' => $grnTx->id,
                'transactionable_id'    => 0,
                'transactionable_type'  => 'TestOutbound',
            ]);
        });

        $result = $invoice->handleCancellation($invoice, 'Attempt cancel after consume');

        $this->assertFalse($result['status']);
        $this->assertFalse($invoice->fresh()->cancelled);
        $this->assertNotSoftDeleted('inventory_transactions', ['id' => $grnTx->id]);
    }

    public function test_cancelling_grn_sets_cancelled_flag_and_moves_from_active_to_cancelled_scope(): void
    {
        $fixtures = $this->resolveTestFixtures();
        $balanceService = app(InventoryBalanceService::class);
        $initialBalance = $balanceService->getCurrentBaseBalance($fixtures['product']->id, $fixtures['store']->id);

        $grn = GoodsReceivedNote::withoutEvents(function () use ($fixtures) {
            return GoodsReceivedNote::create([
                'grn_date'    => now()->toDateString(),
                'store_id'    => $fixtures['store']->id,
                'supplier_id' => $fixtures['supplier']->id,
                'grn_number'  => 'TEST-SOLO-GRN-' . uniqid(),
                'status'      => GoodsReceivedNote::STATUS_APPROVED,
                'cancelled'   => false,
            ]);
        });

        $tx = $this->createInboundTransaction(GoodsReceivedNote::class, $grn->id, $fixtures, 3, 5);

        $this->assertTrue(GoodsReceivedNote::query()->active()->whereKey($grn->id)->exists());
        $this->assertFalse(GoodsReceivedNote::query()->cancelled()->whereKey($grn->id)->exists());

        $result = $grn->handleCancellation($grn, 'Wrong quantities received');

        $this->assertTrue($result['status']);
        $this->assertSame('GRN cancelled successfully.', $result['message']);

        $grn->refresh();
        $this->assertTrue($grn->cancelled);
        $this->assertSame(GoodsReceivedNote::STATUS_CANCELLED, $grn->status);
        $this->assertSame('Wrong quantities received', $grn->cancel_reason);
        $this->assertSame($fixtures['user']->id, $grn->cancelled_by);

        $this->assertFalse(GoodsReceivedNote::query()->active()->whereKey($grn->id)->exists());
        $this->assertTrue(GoodsReceivedNote::query()->cancelled()->whereKey($grn->id)->exists());
        $this->assertSoftDeleted('inventory_transactions', ['id' => $tx->id]);
        $this->assertEquals(
            $initialBalance,
            $balanceService->getCurrentBaseBalance($fixtures['product']->id, $fixtures['store']->id)
        );
    }

    public function test_cancelling_grn_is_blocked_when_linked_purchase_invoice_is_still_active(): void
    {
        $fixtures = $this->resolveTestFixtures();

        $invoice = PurchaseInvoice::create([
            'date'        => now()->toDateString(),
            'supplier_id' => $fixtures['supplier']->id,
            'store_id'    => $fixtures['store']->id,
            'invoice_no'  => 'TEST-ACTIVE-INV-' . uniqid(),
        ]);

        $grn = GoodsReceivedNote::withoutEvents(function () use ($fixtures, $invoice) {
            return GoodsReceivedNote::create([
                'grn_date'                    => now()->toDateString(),
                'purchase_invoice_id'         => $invoice->id,
                'store_id'                    => $fixtures['store']->id,
                'supplier_id'                 => $fixtures['supplier']->id,
                'grn_number'                  => 'TEST-LINKED-GRN-' . uniqid(),
                'status'                      => GoodsReceivedNote::STATUS_APPROVED,
                'is_purchase_invoice_created' => true,
                'cancelled'                   => false,
            ]);
        });

        $result = $grn->handleCancellation($grn, 'Trying to cancel GRN directly');

        $this->assertFalse($result['status']);
        $this->assertStringContainsString($invoice->invoice_no, $result['message']);
        $this->assertFalse($grn->fresh()->cancelled);
        $this->assertSame(GoodsReceivedNote::STATUS_APPROVED, $grn->fresh()->status);
    }

    public function test_cancelling_purchase_invoice_is_blocked_when_remaining_balance_is_insufficient_even_without_source_link(): void
    {
        $fixtures = $this->resolveTestFixtures();

        $invoice = PurchaseInvoice::create([
            'date'        => now()->toDateString(),
            'supplier_id' => $fixtures['supplier']->id,
            'store_id'    => $fixtures['store']->id,
            'invoice_no'  => 'TEST-NEG-INV-' . uniqid(),
        ]);

        $inTx = $this->createInboundTransaction(PurchaseInvoice::class, $invoice->id, $fixtures, 10, 2);

        // Outbound movement WITHOUT source_transaction_id consuming part of the stock
        InventoryTransaction::withoutEvents(function () use ($fixtures) {
            InventoryTransaction::create([
                'product_id'           => $fixtures['product']->id,
                'movement_type'        => InventoryTransaction::MOVEMENT_OUT,
                'quantity'             => 3,
                'package_size'         => 2,
                'price'                => 25,
                'unit_id'              => $fixtures['unit']->id,
                'store_id'             => $fixtures['store']->id,
                'movement_date'        => now(),
                'transaction_date'     => now(),
                'source_transaction_id' => null,
                'transactionable_id'   => 0,
                'transactionable_type' => 'LegacyOutbound',
            ]);
        });

        $result = $invoice->handleCancellation($invoice, 'Attempt cancel with insufficient balance');

        $this->assertFalse($result['status']);
        $this->assertStringContainsString('insufficient remaining stock', $result['message']);
        $this->assertFalse($invoice->fresh()->cancelled);
        $this->assertNotSoftDeleted('inventory_transactions', ['id' => $inTx->id]);
    }

    public function test_cancelling_grn_is_blocked_when_remaining_balance_is_insufficient_even_without_source_link(): void
    {
        $fixtures = $this->resolveTestFixtures();

        $grn = GoodsReceivedNote::withoutEvents(function () use ($fixtures) {
            return GoodsReceivedNote::create([
                'grn_date'    => now()->toDateString(),
                'store_id'    => $fixtures['store']->id,
                'supplier_id' => $fixtures['supplier']->id,
                'grn_number'  => 'TEST-NEG-GRN-' . uniqid(),
                'status'      => GoodsReceivedNote::STATUS_APPROVED,
                'cancelled'   => false,
            ]);
        });

        $inTx = $this->createInboundTransaction(GoodsReceivedNote::class, $grn->id, $fixtures, 8, 2);

        // Outbound movement WITHOUT source_transaction_id consuming part of the stock
        InventoryTransaction::withoutEvents(function () use ($fixtures) {
            InventoryTransaction::create([
                'product_id'           => $fixtures['product']->id,
                'movement_type'        => InventoryTransaction::MOVEMENT_OUT,
                'quantity'             => 2,
                'package_size'         => 2,
                'price'                => 25,
                'unit_id'              => $fixtures['unit']->id,
                'store_id'             => $fixtures['store']->id,
                'movement_date'        => now(),
                'transaction_date'     => now(),
                'source_transaction_id' => null,
                'transactionable_id'   => 0,
                'transactionable_type' => 'LegacyOutbound',
            ]);
        });

        $result = $grn->handleCancellation($grn, 'Attempt cancel GRN with insufficient balance');

        $this->assertFalse($result['status']);
        $this->assertStringContainsString('insufficient remaining stock', $result['message']);
        $this->assertFalse($grn->fresh()->cancelled);
        $this->assertSame(GoodsReceivedNote::STATUS_APPROVED, $grn->fresh()->status);
        $this->assertNotSoftDeleted('inventory_transactions', ['id' => $inTx->id]);
    }
}
