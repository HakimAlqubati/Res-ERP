<?php

declare(strict_types=1);

namespace App\Exports\StocktakeTemplate;

use App\Services\Stock\StockInventory\StocktakeTemplateSignatureService;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class StocktakeTemplateMetaSheet extends StringValueBinder implements FromArray, WithCustomValueBinder, WithEvents, WithTitle
{
    /**
     * @param  array<string, mixed>  $metaPayload
     */
    public function __construct(
        private readonly array $metaPayload,
    ) {}

    public function title(): string
    {
        return StocktakeTemplateSignatureService::META_SHEET_NAME;
    }

    /**
     * @return array<int, array{0: string, 1: string}>
     */
    public function array(): array
    {
        $rows = [];

        foreach ($this->metaPayload as $key => $value) {
            $rows[] = [(string) $key, (string) $value];
        }

        return $rows;
    }

    /**
     * @return array<class-string, callable>
     */
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $sheet->setSheetState(Worksheet::SHEETSTATE_VERYHIDDEN);

                $protection = $sheet->getProtection();
                $protection->setSheet(true);
                $protection->setPassword(substr(hash('sha256', (string) config('app.key', 'stocktake-meta')), 0, 16));
            },
        ];
    }
}
