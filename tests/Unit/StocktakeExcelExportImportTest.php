<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exports\StocktakeTemplate\StocktakeTemplateExport;
use App\Services\Inventory\InventoryBalanceService;
use App\Services\Stock\StockInventory\Exceptions\StocktakeExcelImportException;
use App\Services\Stock\StockInventory\StockInventoryRowBuilder;
use App\Services\Stock\StockInventory\StocktakeExcelImportService;
use App\Services\Stock\StockInventory\StocktakeTemplateSignatureService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Protection;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class StocktakeExcelExportImportTest extends TestCase
{
    private StocktakeTemplateSignatureService $signatureService;
    private StockInventoryRowBuilder $rowBuilder;
    private StocktakeExcelImportService $importService;

    /** @var string[] */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:' . base64_encode(str_repeat('a', 32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
        ]);

        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $this->createSchema();
        $this->seedFixtures();

        $this->signatureService = new StocktakeTemplateSignatureService();
        $this->rowBuilder       = new StockInventoryRowBuilder();
        $this->importService    = new StocktakeExcelImportService(
            $this->signatureService,
            $this->rowBuilder,
            new InventoryBalanceService(),
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_signature_verification_detects_tampering(): void
    {
        $meta = $this->signatureService->buildMetaPayload(
            storeId: 1,
            storeName: 'Main Store',
            inventoryDate: '2026-12-08',
            categoryId: 1,
            unitPreference: 'smallest',
            blindCount: false,
            rowCount: 2,
        );

        $this->assertTrue($this->signatureService->verify($meta));

        $tamperedStore = $meta;
        $tamperedStore['store_id'] = '2';
        $this->assertFalse($this->signatureService->verify($tamperedStore));

        $missingSignature = $meta;
        unset($missingSignature['signature']);
        $this->assertFalse($this->signatureService->verify($missingSignature));
    }

    public function test_export_generates_english_protected_template_and_imports_with_server_balances(): void
    {
        $filePath = $this->exportTemplateToTempFile(
            storeId: 1,
            inventoryDate: '2026-12-08',
            categoryId: 1,
            unitPreference: 'smallest',
            blindCount: false,
        );

        // Verify exported workbook structure, English-only headers, and protection
        $spreadsheet = IOFactory::load($filePath);
        $dataSheet   = $spreadsheet->getSheetByName(StocktakeTemplateSignatureService::DATA_SHEET_NAME);
        $metaSheet   = $spreadsheet->getSheetByName(StocktakeTemplateSignatureService::META_SHEET_NAME);

        $this->assertNotNull($dataSheet);
        $this->assertNotNull($metaSheet);
        $this->assertSame(Worksheet::SHEETSTATE_VERYHIDDEN, $metaSheet->getSheetState());
        $this->assertTrue($dataSheet->getProtection()->getSheet());

        // Verify English-only headers (no Arabic characters in Row 1-5 labels/headers)
        for ($r = 1; $r <= 5; $r++) {
            foreach (range('A', 'J') as $col) {
                $val = (string) ($dataSheet->getCell("{$col}{$r}")->getValue() ?? '');
                $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $val, "Unexpected Arabic label in {$col}{$r}: {$val}");
            }
        }

        // Physical Qty column (G) must be unlocked, Product Code (A) must be locked
        $this->assertSame(
            Protection::PROTECTION_UNPROTECTED,
            $dataSheet->getStyle('G6')->getProtection()->getLocked()
        );
        $this->assertNotSame(
            Protection::PROTECTION_UNPROTECTED,
            $dataSheet->getStyle('A6')->getProtection()->getLocked()
        );

        // Fill Physical Qty: Row 6 (P001, system=10) -> 8.5, Row 7 (P002, system=4) -> 0
        // Also tamper with System Qty cell F6 to prove server ignores Excel's System Qty
        $dataSheet->setCellValue('F6', 9999);
        $dataSheet->setCellValue('G6', 8.5);
        $dataSheet->setCellValue('G7', 0);

        $writer = new Xlsx($spreadsheet);
        $writer->save($filePath);
        $spreadsheet->disconnectWorksheets();

        // Import without any authenticated user (verifies no user store permission check)
        $result = $this->importService->import(
            filePath: $filePath,
            expectedStoreId: 1,
            inventoryDate: '2026-12-08',
            emptyRowsPolicy: StocktakeExcelImportService::EMPTY_POLICY_SKIP,
        );

        $this->assertSame(2, $result->importedCount);
        $this->assertSame(0, $result->skippedEmptyCount);
        $this->assertSame(2, $result->discrepancyCount);
        $this->assertSame([101, 102], $result->productIdsPool);

        // Row 0 => P001: system=10.0 (from DB, NOT 9999), physical=8.5, diff=-1.5
        $this->assertSame(101, $result->rows[0]['product_id']);
        $this->assertSame(10.0, $result->rows[0]['system_quantity']);
        $this->assertSame(8.5, $result->rows[0]['physical_quantity']);
        $this->assertSame(-1.5, $result->rows[0]['difference']);

        // Row 1 => P002: system=4.0, physical=0.0 (zero preserved, NOT treated as empty), diff=-4.0
        $this->assertSame(102, $result->rows[1]['product_id']);
        $this->assertSame(4.0, $result->rows[1]['system_quantity']);
        $this->assertSame(0.0, $result->rows[1]['physical_quantity']);
        $this->assertSame(-4.0, $result->rows[1]['difference']);
    }

    public function test_blind_count_export_omits_system_qty_and_handles_empty_rows_policies(): void
    {
        $filePath = $this->exportTemplateToTempFile(
            storeId: 1,
            inventoryDate: '2026-12-08',
            categoryId: 1,
            unitPreference: 'smallest',
            blindCount: true,
        );

        $spreadsheet = IOFactory::load($filePath);
        $dataSheet   = $spreadsheet->getSheetByName(StocktakeTemplateSignatureService::DATA_SHEET_NAME);

        // In Blind Count mode, Physical Qty shifts to column F and System Qty does not exist
        $this->assertSame('Physical Qty', $dataSheet->getCell('F5')->getValue());
        $this->assertNotSame('System Qty', $dataSheet->getCell('F5')->getValue());

        // Fill only Row 6; leave Row 7 empty
        $dataSheet->setCellValue('F6', 10);
        (new Xlsx($spreadsheet))->save($filePath);
        $spreadsheet->disconnectWorksheets();

        // 1) SKIP policy: imports Row 6, skips Row 7
        $result = $this->importService->import(
            filePath: $filePath,
            expectedStoreId: 1,
            inventoryDate: '2026-12-08',
            emptyRowsPolicy: StocktakeExcelImportService::EMPTY_POLICY_SKIP,
        );

        $this->assertSame(1, $result->importedCount);
        $this->assertSame(1, $result->skippedEmptyCount);
        $this->assertSame(0, $result->discrepancyCount);

        // 2) FAIL policy: rejects because Row 7 is empty
        try {
            $this->importService->import(
                filePath: $filePath,
                expectedStoreId: 1,
                inventoryDate: '2026-12-08',
                emptyRowsPolicy: StocktakeExcelImportService::EMPTY_POLICY_FAIL,
            );
            $this->fail('Expected StocktakeExcelImportException for empty row under FAIL policy.');
        } catch (StocktakeExcelImportException $e) {
            $this->assertNotEmpty($e->errors);
            $this->assertStringContainsString('Row 7', $e->errors[0]);
        }
    }

    public function test_manual_excel_file_without_meta_sheet_is_rejected(): void
    {
        $manualPath = $this->makeTempPath();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Stocktake');
        $sheet->fromArray(['Product Code', 'Product Name', 'Physical Qty', '_product_id', '_unit_id'], null, 'A5');
        $sheet->fromArray(['P001', 'Sugar', 10, 101, 1], null, 'A6');
        (new Xlsx($spreadsheet))->save($manualPath);
        $spreadsheet->disconnectWorksheets();

        $this->expectException(StocktakeExcelImportException::class);
        $this->expectExceptionMessage('Manual or unrecognized Excel files are not allowed');

        $this->importService->import($manualPath, 1, '2026-12-08');
    }

    public function test_store_mismatch_between_template_and_selected_store_is_rejected(): void
    {
        $filePath = $this->exportTemplateToTempFile(
            storeId: 1,
            inventoryDate: '2026-12-08',
            categoryId: 1,
        );

        $this->expectException(StocktakeExcelImportException::class);
        $this->expectExceptionMessage('Store mismatch');

        // Template was exported for Store 1, trying to import into Store 2
        $this->importService->import($filePath, 2, '2026-12-08');
    }

    public function test_tampered_meta_store_id_fails_signature_verification(): void
    {
        $filePath = $this->exportTemplateToTempFile(
            storeId: 1,
            inventoryDate: '2026-12-08',
            categoryId: 1,
        );

        $spreadsheet = IOFactory::load($filePath);
        $metaSheet   = $spreadsheet->getSheetByName(StocktakeTemplateSignatureService::META_SHEET_NAME);

        // Tamper store_id in _meta from 1 to 2 without updating HMAC signature
        for ($r = 1; $r <= $metaSheet->getHighestRow(); $r++) {
            if ($metaSheet->getCell("A{$r}")->getValue() === 'store_id') {
                $metaSheet->setCellValue("B{$r}", '2');
            }
        }

        (new Xlsx($spreadsheet))->save($filePath);
        $spreadsheet->disconnectWorksheets();

        $this->expectException(StocktakeExcelImportException::class);
        $this->expectExceptionMessage('Template integrity check failed');

        $this->importService->import($filePath, 2, '2026-12-08');
    }

    public function test_negative_and_duplicate_rows_are_rejected_with_row_numbers(): void
    {
        $filePath = $this->exportTemplateToTempFile(
            storeId: 1,
            inventoryDate: '2026-12-08',
            categoryId: 1,
        );

        $spreadsheet = IOFactory::load($filePath);
        $dataSheet   = $spreadsheet->getSheetByName(StocktakeTemplateSignatureService::DATA_SHEET_NAME);

        // Row 6: negative quantity; Row 7: duplicate product_id (101)
        $dataSheet->setCellValue('G6', -5);
        $dataSheet->setCellValue('G7', 3);
        $dataSheet->setCellValue('I7', 101);
        $dataSheet->setCellValue('G8', 5);
        $dataSheet->setCellValue('I8', 101);
        $dataSheet->setCellValue('J8', 1);

        (new Xlsx($spreadsheet))->save($filePath);
        $spreadsheet->disconnectWorksheets();

        try {
            $this->importService->import($filePath, 1, '2026-12-08');
            $this->fail('Expected StocktakeExcelImportException for invalid rows.');
        } catch (StocktakeExcelImportException $e) {
            $formatted = $e->formattedErrors();
            $this->assertStringContainsString('Row 6', $formatted);
            $this->assertStringContainsString('Row 8', $formatted);
            $this->assertStringContainsString('Duplicate product', $formatted);
        }
    }

    public function test_row_builder_paginates_rows_into_one_indexed_pages(): void
    {
        $rows  = array_map(fn (int $i) => ['product_id' => $i], range(1, 45));
        $pages = $this->rowBuilder->paginateRows($rows, 20);

        $this->assertSame([1, 2, 3], array_keys($pages));
        $this->assertCount(20, $pages[1]);
        $this->assertCount(20, $pages[2]);
        $this->assertCount(5, $pages[3]);
    }

    private function exportTemplateToTempFile(
        int $storeId,
        string $inventoryDate,
        ?int $categoryId = null,
        string $unitPreference = 'smallest',
        bool $blindCount = false,
    ): string {
        $path = $this->makeTempPath();

        $raw = Excel::raw(
            new StocktakeTemplateExport(
                storeId: $storeId,
                inventoryDate: $inventoryDate,
                categoryId: $categoryId,
                unitPreference: $unitPreference,
                blindCount: $blindCount,
            ),
            \Maatwebsite\Excel\Excel::XLSX
        );

        file_put_contents($path, $raw);

        return $path;
    }

    private function makeTempPath(): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'stocktake_test_' . uniqid('', true) . '.xlsx';
        $this->tempFiles[] = $path;

        return $path;
    }

    private function createSchema(): void
    {
        Schema::create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('active')->default(true);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('active')->default(true);
            $table->boolean('for_pos')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name');
            $table->unsignedBigInteger('category_id')->nullable();
            $table->boolean('active')->default(true);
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
    }

    private function seedFixtures(): void
    {
        DB::table('stores')->insert([
            ['id' => 1, 'name' => 'Main Store', 'active' => 1],
            ['id' => 2, 'name' => 'Branch Store', 'active' => 1],
        ]);

        DB::table('categories')->insert([
            ['id' => 1, 'name' => 'Dry Goods', 'active' => 1, 'for_pos' => 0],
        ]);

        DB::table('units')->insert([
            ['id' => 1, 'name' => 'KG'],
            ['id' => 2, 'name' => 'Box'],
        ]);

        DB::table('products')->insert([
            ['id' => 101, 'code' => 'P001', 'name' => 'Sugar', 'category_id' => 1, 'active' => 1],
            ['id' => 102, 'code' => 'P002', 'name' => 'Flour', 'category_id' => 1, 'active' => 1],
        ]);

        DB::table('unit_prices')->insert([
            ['id' => 1, 'product_id' => 101, 'unit_id' => 1, 'package_size' => 1, 'usage_scope' => 'all'],
            ['id' => 2, 'product_id' => 101, 'unit_id' => 2, 'package_size' => 10, 'usage_scope' => 'all'],
            ['id' => 3, 'product_id' => 102, 'unit_id' => 1, 'package_size' => 1, 'usage_scope' => 'all'],
        ]);

        DB::table('inventory_transactions')->insert([
            [
                'product_id'         => 101,
                'store_id'           => 1,
                'unit_id'            => 1,
                'movement_type'      => 'in',
                'quantity'           => 10,
                'package_size'       => 1,
                'remaining_quantity' => 10,
                'movement_date'      => '2026-12-08 08:00:00',
            ],
            [
                'product_id'         => 102,
                'store_id'           => 1,
                'unit_id'            => 1,
                'movement_type'      => 'in',
                'quantity'           => 4,
                'package_size'       => 1,
                'remaining_quantity' => 4,
                'movement_date'      => '2026-12-08 08:00:00',
            ],
        ]);
    }
}
