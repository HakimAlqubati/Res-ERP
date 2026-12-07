<?php

declare(strict_types=1);

namespace App\Services\Stock\StockInventory;

use App\Models\Product;
use App\Models\Store;
use App\Services\Inventory\InventoryBalanceService;
use App\Services\Stock\StockInventory\DTOs\StocktakeImportResult;
use App\Services\Stock\StockInventory\Exceptions\StocktakeExcelImportException;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Throwable;

class StocktakeExcelImportService
{
    public const EMPTY_POLICY_SKIP = 'skip';
    public const EMPTY_POLICY_FAIL = 'fail';

    public function __construct(
        private readonly StocktakeTemplateSignatureService $signatureService,
        private readonly StockInventoryRowBuilder $rowBuilder,
        private readonly InventoryBalanceService $balanceService,
    ) {}

    /**
     * Validate an official exported stocktake Excel file and hydrate form-ready rows.
     *
     * @throws StocktakeExcelImportException
     */
    public function import(
        string $filePath,
        int $expectedStoreId,
        string $inventoryDate,
        string $emptyRowsPolicy = self::EMPTY_POLICY_SKIP
    ): StocktakeImportResult {
        if ($expectedStoreId <= 0) {
            throw new StocktakeExcelImportException('Please select a store before importing an Excel file.');
        }

        $spreadsheet = $this->loadSpreadsheet($filePath);

        try {
            $meta = $this->extractAndVerifyMeta($spreadsheet);
            $this->assertStoreMatches($meta, $expectedStoreId);

            $rawRows = $this->extractRawRows($spreadsheet);
        } finally {
            $spreadsheet->disconnectWorksheets();
        }

        if (empty($rawRows)) {
            throw new StocktakeExcelImportException('The uploaded stocktake template contains no product rows.');
        }

        [$validatedRows, $productsById, $skippedEmptyCount] = $this->validateAndNormalizeRows($rawRows, $emptyRowsPolicy);

        return $this->hydrateResult(
            validatedRows: $validatedRows,
            productsById: $productsById,
            storeId: $expectedStoreId,
            inventoryDate: $inventoryDate,
            meta: $meta,
            totalRowsInFile: count($rawRows),
            skippedEmptyCount: $skippedEmptyCount,
        );
    }

    private function loadSpreadsheet(string $filePath): Spreadsheet
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new StocktakeExcelImportException('The uploaded Excel file could not be read.');
        }

        try {
            $reader = IOFactory::createReaderForFile($filePath);
            $reader->setReadDataOnly(true);

            return $reader->load($filePath);
        } catch (Throwable) {
            throw new StocktakeExcelImportException('Invalid Excel file. Please upload a valid .xlsx file exported from the system.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function extractAndVerifyMeta(Spreadsheet $spreadsheet): array
    {
        $metaSheet = $spreadsheet->getSheetByName(StocktakeTemplateSignatureService::META_SHEET_NAME);

        if ($metaSheet === null) {
            throw new StocktakeExcelImportException(
                'Manual or unrecognized Excel files are not allowed. Please upload an official template exported from the system.'
            );
        }

        $meta = [];
        $highestRow = $metaSheet->getHighestRow();

        for ($row = 1; $row <= $highestRow; $row++) {
            $key = trim((string) $metaSheet->getCell("A{$row}")->getValue());
            if ($key === '') {
                continue;
            }
            $meta[$key] = (string) ($metaSheet->getCell("B{$row}")->getValue() ?? '');
        }

        if (! $this->signatureService->verify($meta)) {
            throw new StocktakeExcelImportException(
                'Template integrity check failed. Only untampered Excel templates exported from this system are accepted.'
            );
        }

        return $meta;
    }

    /**
     * Enforce exact store match with the exported template without checking user store permissions.
     *
     * @param  array<string, mixed>  $meta
     */
    private function assertStoreMatches(array $meta, int $expectedStoreId): void
    {
        $templateStoreId = (int) ($meta['store_id'] ?? 0);

        if ($templateStoreId !== $expectedStoreId) {
            $templateStoreName = (string) ($meta['store_name'] ?? "Store #{$templateStoreId}");
            $selectedStoreName = Store::whereKey($expectedStoreId)->value('name') ?? "Store #{$expectedStoreId}";

            throw new StocktakeExcelImportException(
                "Store mismatch: this template was exported for \"{$templateStoreName}\", but \"{$selectedStoreName}\" is currently selected."
            );
        }

        if (! Store::whereKey($expectedStoreId)->exists()) {
            throw new StocktakeExcelImportException("Selected store (#{$expectedStoreId}) does not exist.");
        }
    }

    /**
     * Read product rows dynamically by column header name so Blind Count column omission works seamlessly.
     *
     * @return array<int, array{row_number: int, product_id: int, unit_id: int, product_code: string, physical_raw: mixed}>
     */
    private function extractRawRows(Spreadsheet $spreadsheet): array
    {
        $dataSheet = $spreadsheet->getSheetByName(StocktakeTemplateSignatureService::DATA_SHEET_NAME);

        if ($dataSheet === null) {
            throw new StocktakeExcelImportException(
                'Missing "' . StocktakeTemplateSignatureService::DATA_SHEET_NAME . '" worksheet in the uploaded template.'
            );
        }

        $headerRow = StocktakeTemplateSignatureService::HEADER_ROW;
        $highestColumn = $dataSheet->getHighestColumn($headerRow);
        $headerCells = $dataSheet->rangeToArray("A{$headerRow}:{$highestColumn}{$headerRow}", null, false, false, true);
        $headerMap = [];

        foreach (($headerCells[$headerRow] ?? []) as $colLetter => $heading) {
            $normalized = strtolower(trim((string) $heading));
            if ($normalized !== '') {
                $headerMap[$normalized] = $colLetter;
            }
        }

        $productIdCol = $headerMap['_product_id'] ?? null;
        $unitIdCol    = $headerMap['_unit_id'] ?? null;
        $physicalCol  = $headerMap['physical qty'] ?? null;
        $codeCol      = $headerMap['product code'] ?? null;

        if (! $productIdCol || ! $unitIdCol || ! $physicalCol) {
            throw new StocktakeExcelImportException(
                'Template columns were altered or are incomplete. Please re-export a fresh stocktake template.'
            );
        }

        $rows = [];
        $highestRow = $dataSheet->getHighestRow();
        $firstDataRow = StocktakeTemplateSignatureService::FIRST_DATA_ROW;

        for ($rowNum = $firstDataRow; $rowNum <= $highestRow; $rowNum++) {
            $productIdRaw = $dataSheet->getCell("{$productIdCol}{$rowNum}")->getValue();
            $unitIdRaw    = $dataSheet->getCell("{$unitIdCol}{$rowNum}")->getValue();
            $codeRaw      = $codeCol ? trim((string) ($dataSheet->getCell("{$codeCol}{$rowNum}")->getValue() ?? '')) : '';
            $physicalRaw  = $dataSheet->getCell("{$physicalCol}{$rowNum}")->getValue();

            // Skip completely blank trailing rows
            if ($this->isEmptyCell($productIdRaw) && $this->isEmptyCell($unitIdRaw) && $codeRaw === '' && $this->isEmptyCell($physicalRaw)) {
                continue;
            }

            $rows[] = [
                'row_number'   => $rowNum,
                'product_id'   => (int) $productIdRaw,
                'unit_id'      => (int) $unitIdRaw,
                'product_code' => $codeRaw,
                'physical_raw' => $physicalRaw,
            ];
        }

        return $rows;
    }

    /**
     * Validate all rows in batch (single DB query for products & units) and collect all row errors.
     *
     * @param  array<int, array{row_number: int, product_id: int, unit_id: int, product_code: string, physical_raw: mixed}>  $rawRows
     * @return array{0: array<int, array{product_id: int, unit_id: int, physical_qty: float}>, 1: Collection<int, Product>, 2: int}
     */
    private function validateAndNormalizeRows(array $rawRows, string $emptyRowsPolicy): array
    {
        $productIds = array_values(array_unique(array_filter(
            array_column($rawRows, 'product_id'),
            fn (int $id) => $id > 0
        )));

        /** @var Collection<int, Product> $productsById */
        $productsById = Product::query()
            ->whereIn('id', $productIds)
            ->where('active', 1)
            ->with(['supplyOutUnitPrices.unit'])
            ->get()
            ->keyBy('id');

        $errors = [];
        $seenProductIds = [];
        $validatedRows = [];
        $skippedEmptyCount = 0;

        foreach ($rawRows as $raw) {
            $rowNum    = $raw['row_number'];
            $productId = $raw['product_id'];
            $unitId    = $raw['unit_id'];
            $codeLabel = $raw['product_code'] !== '' ? " ({$raw['product_code']})" : '';

            if ($this->isEmptyCell($raw['physical_raw'])) {
                if ($emptyRowsPolicy === self::EMPTY_POLICY_FAIL) {
                    $errors[] = "Row {$rowNum}{$codeLabel}: Physical Qty is empty.";
                } else {
                    $skippedEmptyCount++;
                }

                continue;
            }

            if ($productId <= 0 || ! $productsById->has($productId)) {
                $errors[] = "Row {$rowNum}{$codeLabel}: Product does not exist or is inactive.";
                continue;
            }

            if (isset($seenProductIds[$productId])) {
                $errors[] = "Row {$rowNum}{$codeLabel}: Duplicate product (already appeared on row {$seenProductIds[$productId]}).";
                continue;
            }

            $product = $productsById->get($productId);
            $hasUnit = ($product->supplyOutUnitPrices ?? collect())->contains('unit_id', $unitId);

            if ($unitId <= 0 || ! $hasUnit) {
                $errors[] = "Row {$rowNum}{$codeLabel}: Unit is not configured for this product.";
                continue;
            }

            $parsedQty = $this->parsePhysicalQuantity($raw['physical_raw']);
            if ($parsedQty === null) {
                $errors[] = "Row {$rowNum}{$codeLabel}: Physical Qty must be a valid number greater than or equal to 0.";
                continue;
            }

            $seenProductIds[$productId] = $rowNum;
            $validatedRows[] = [
                'product_id'   => $productId,
                'unit_id'      => $unitId,
                'physical_qty' => $parsedQty,
            ];
        }

        if (! empty($errors)) {
            throw new StocktakeExcelImportException('Excel import failed due to validation errors:', $errors);
        }

        if (empty($validatedRows)) {
            throw new StocktakeExcelImportException('No items with Physical Qty values were found to import.');
        }

        return [$validatedRows, $productsById, $skippedEmptyCount];
    }

    /**
     * Batch-fetch live system balances as of inventoryDate and build form-ready rows.
     *
     * @param  array<int, array{product_id: int, unit_id: int, physical_qty: float}>  $validatedRows
     * @param  Collection<int, Product>  $productsById
     * @param  array<string, mixed>  $meta
     */
    private function hydrateResult(
        array $validatedRows,
        Collection $productsById,
        int $storeId,
        string $inventoryDate,
        array $meta,
        int $totalRowsInFile,
        int $skippedEmptyCount
    ): StocktakeImportResult {
        $importedProductIds = array_column($validatedRows, 'product_id');
        $importedProducts   = $productsById->only($importedProductIds)->values();

        $unitBalancesByProduct = $this->balanceService->getUnitBalancesForProducts(
            $storeId,
            $importedProducts,
            $inventoryDate
        );

        $rows = [];
        $discrepancyCount = 0;

        foreach ($validatedRows as $item) {
            /** @var Product $product */
            $product = $productsById->get($item['product_id']);
            $row = $this->rowBuilder->buildRow(
                product: $product,
                unitId: $item['unit_id'],
                unitBalancesByProduct: $unitBalancesByProduct,
                physicalQtyOverride: $item['physical_qty'],
            );

            if ($row['difference'] !== 0.0) {
                $discrepancyCount++;
            }

            $rows[] = $row;
        }

        return new StocktakeImportResult(
            rows: $rows,
            productIdsPool: $importedProductIds,
            totalRowsInFile: $totalRowsInFile,
            importedCount: count($rows),
            skippedEmptyCount: $skippedEmptyCount,
            discrepancyCount: $discrepancyCount,
            meta: $meta,
        );
    }

    private function isEmptyCell(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        return is_string($value) && trim($value) === '';
    }

    private function parsePhysicalQuantity(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            $num = (float) $value;
        } elseif (is_string($value)) {
            $trimmed = str_replace(',', '', trim($value));
            if ($trimmed === '' || ! is_numeric($trimmed)) {
                return null;
            }
            $num = (float) $trimmed;
        } else {
            return null;
        }

        if (! is_finite($num) || $num < 0) {
            return null;
        }

        return $this->rowBuilder->normalizeFloat($num);
    }
}
