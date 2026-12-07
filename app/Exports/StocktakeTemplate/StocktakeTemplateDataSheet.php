<?php

declare(strict_types=1);

namespace App\Exports\StocktakeTemplate;

use App\Services\Stock\StockInventory\StocktakeTemplateSignatureService;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Protection;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class StocktakeTemplateDataSheet implements FromArray, ShouldAutoSize, WithEvents, WithTitle
{
    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function __construct(
        private readonly array $rows,
        private readonly string $storeName,
        private readonly string $inventoryDate,
        private readonly string $categoryName,
        private readonly string $unitPreference,
        private readonly bool $blindCount,
        private readonly string $generatedAt,
    ) {}

    public function title(): string
    {
        return StocktakeTemplateSignatureService::DATA_SHEET_NAME;
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $output = [
            // Row 1: Title
            ['STOCKTAKE WORKSHEET'],
            // Row 2: Metadata line 1
            ['Store:', $this->storeName, 'Inventory Date:', $this->inventoryDate, 'Category:', $this->categoryName],
            // Row 3: Metadata line 2
            ['Unit Preference:', ucfirst($this->unitPreference), 'Blind Count:', $this->blindCount ? 'Yes' : 'No', 'Generated At:', $this->generatedAt],
            // Row 4: Spacer (non-empty array so row 4 is preserved and headers land on row 5)
            [''],
            // Row 5: Table Headers (English-only)
            $this->headings(),
        ];

        foreach ($this->rows as $row) {
            $line = [
                $row['code'],
                $row['name'],
                $row['category'],
                $row['unit_name'],
                $row['package_size'],
            ];

            if (! $this->blindCount) {
                $line[] = $row['system_qty'];
            }

            // Physical Qty (empty by default), Remarks (empty), hidden _product_id, hidden _unit_id
            $line[] = null;
            $line[] = null;
            $line[] = $row['product_id'];
            $line[] = $row['unit_id'];

            $output[] = $line;
        }

        return $output;
    }

    /**
     * @return array<int, string>
     */
    private function headings(): array
    {
        $headers = [
            'Product Code',
            'Product Name',
            'Category',
            'Unit',
            'Package Size',
        ];

        if (! $this->blindCount) {
            $headers[] = 'System Qty';
        }

        $headers[] = 'Physical Qty';
        $headers[] = 'Remarks';
        $headers[] = '_product_id';
        $headers[] = '_unit_id';

        return $headers;
    }

    /**
     * @return array<class-string, callable>
     */
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $this->applyStylesAndProtection($event->sheet->getDelegate());
            },
        ];
    }

    private function applyStylesAndProtection(Worksheet $sheet): void
    {
        $headerRow    = StocktakeTemplateSignatureService::HEADER_ROW;
        $firstDataRow = StocktakeTemplateSignatureService::FIRST_DATA_ROW;
        $lastDataRow  = max($firstDataRow, $firstDataRow + count($this->rows) - 1);

        $visibleLastCol = $this->blindCount ? 'G' : 'H';
        $physicalCol    = $this->blindCount ? 'F' : 'G';
        $remarksCol     = $this->blindCount ? 'G' : 'H';
        $productIdCol   = $this->blindCount ? 'H' : 'I';
        $unitIdCol      = $this->blindCount ? 'I' : 'J';
        $lockedLastCol  = $this->blindCount ? 'E' : 'F';

        // 1. Title banner (Row 1)
        $sheet->mergeCells("A1:{$visibleLastCol}1");
        $sheet->getStyle("A1:{$visibleLastCol}1")->applyFromArray([
            'font'      => ['bold' => true, 'size' => 14, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '145A50']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(28);

        // 2. Metadata block (Rows 2–3)
        $sheet->getStyle("A2:{$visibleLastCol}3")->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F3F7F6']],
            'font' => ['size' => 10, 'color' => ['rgb' => '1F2937']],
        ]);
        foreach (['A2', 'C2', 'E2', 'A3', 'C3', 'E3'] as $labelCell) {
            $sheet->getStyle($labelCell)->getFont()->setBold(true);
        }

        // 3. Table header (Row 5)
        $sheet->getStyle("A{$headerRow}:{$visibleLastCol}{$headerRow}")->applyFromArray([
            'font'      => ['bold' => true, 'size' => 11, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '145A50']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '2C6F65']]],
        ]);
        $sheet->getRowDimension($headerRow)->setRowHeight(24);

        // 4. Data rows styling & cell protection
        if (! empty($this->rows)) {
            $sheet->getStyle("A{$firstDataRow}:{$visibleLastCol}{$lastDataRow}")->applyFromArray([
                'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'D6D9DC']]],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            ]);

            // Read-only columns shaded light gray
            $sheet->getStyle("A{$firstDataRow}:{$lockedLastCol}{$lastDataRow}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F3F4F6']],
            ]);

            // Editable Physical Qty column shaded soft yellow & unlocked
            $sheet->getStyle("{$physicalCol}{$firstDataRow}:{$physicalCol}{$lastDataRow}")->applyFromArray([
                'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FFFBEB']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            ]);
            $sheet->getStyle("{$physicalCol}{$firstDataRow}:{$physicalCol}{$lastDataRow}")
                ->getProtection()
                ->setLocked(Protection::PROTECTION_UNPROTECTED);

            // Editable Remarks column unlocked
            $sheet->getStyle("{$remarksCol}{$firstDataRow}:{$remarksCol}{$lastDataRow}")
                ->getProtection()
                ->setLocked(Protection::PROTECTION_UNPROTECTED);

            // Center-align numeric read-only columns
            $sheet->getStyle("D{$firstDataRow}:{$lockedLastCol}{$lastDataRow}")
                ->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_CENTER);

            // Apply numeric Data Validation (>= 0) on Physical Qty cells
            $this->applyPhysicalQtyValidation($sheet, $physicalCol, $firstDataRow, $lastDataRow);
        }

        // 5. Hide internal ID columns
        $sheet->getColumnDimension($productIdCol)->setVisible(false);
        $sheet->getColumnDimension($unitIdCol)->setVisible(false);

        // 6. Set comfortable minimum widths on editable columns
        $sheet->getColumnDimension($physicalCol)->setAutoSize(false);
        $sheet->getColumnDimension($physicalCol)->setWidth(16);
        $sheet->getColumnDimension($remarksCol)->setAutoSize(false);
        $sheet->getColumnDimension($remarksCol)->setWidth(24);

        // 7. Freeze header rows & enable sheet protection
        $sheet->freezePane("A{$firstDataRow}");

        $protection = $sheet->getProtection();
        $protection->setSheet(true);
        $protection->setSort(false);
        $protection->setInsertRows(false);
        $protection->setDeleteRows(false);
        $protection->setInsertColumns(false);
        $protection->setDeleteColumns(false);
        $protection->setFormatCells(false);
        $protection->setPassword(substr(hash('sha256', (string) config('app.key', 'stocktake')), 0, 16));
    }

    private function applyPhysicalQtyValidation(
        Worksheet $sheet,
        string $column,
        int $firstRow,
        int $lastRow
    ): void {
        $validation = new DataValidation();
        $validation->setType(DataValidation::TYPE_DECIMAL);
        $validation->setErrorStyle(DataValidation::STYLE_STOP);
        $validation->setAllowBlank(true);
        $validation->setShowInputMessage(true);
        $validation->setShowErrorMessage(true);
        $validation->setOperator(DataValidation::OPERATOR_GREATERTHANOREQUAL);
        $validation->setFormula1('0');
        $validation->setPromptTitle('Physical Qty');
        $validation->setPrompt('Enter a non-negative number (e.g., 0, 5, 12.5). Leave blank to skip.');
        $validation->setErrorTitle('Invalid Quantity');
        $validation->setError('Physical Qty must be a number greater than or equal to 0.');

        for ($row = $firstRow; $row <= $lastRow; $row++) {
            $sheet->getCell("{$column}{$row}")->setDataValidation(clone $validation);
        }
    }
}
