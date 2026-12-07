<?php

declare(strict_types=1);

namespace App\Services\Stock\StockInventory\DTOs;

final readonly class StocktakeImportResult
{
    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  int[]  $productIdsPool
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public array $rows,
        public array $productIdsPool,
        public int $totalRowsInFile,
        public int $importedCount,
        public int $skippedEmptyCount,
        public int $discrepancyCount,
        public array $meta,
    ) {}

    public function summaryMessage(): string
    {
        $parts = [
            "Imported {$this->importedCount} item(s)",
        ];

        if ($this->skippedEmptyCount > 0) {
            $parts[] = "skipped {$this->skippedEmptyCount} empty row(s)";
        }

        $parts[] = "{$this->discrepancyCount} item(s) with quantity differences";

        return implode(', ', $parts) . '.';
    }
}
