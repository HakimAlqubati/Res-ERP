<?php

namespace App\Filament\Resources\OrderReportsResource\Pages;

use Filament\Actions\Action;
use App\Filament\Resources\OrderReportsResource\ReportProductQuantitiesForResellerResource;
use App\Filament\Resources\OrderReportsResource\ReportProductQuantitiesResource;
use App\Models\Branch;
use App\Models\Order;
use App\Models\Product;
use App\Repositories\Products\ProductRepository;
use App\Services\Reports\ResellerBranches\ResellerDeliveryOrderTotalsCalculator;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Layout;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Mccarlosen\LaravelMpdf\Facades\LaravelMpdf  as PDF;

class ListReportProductQuantitiesForReseller extends ListRecords
{
    protected static string $resource = ReportProductQuantitiesForResellerResource::class;

    protected string $view = 'filament.pages.order-reports.report-product-quantities-for-receller';

    public function getTableRecordKey(Model|array $record): string
    {
        $attributes = $record->getAttributes();
        return $attributes['product'] . '-' . $attributes['branch'] . '-' . $attributes['unit'];
    }





    protected function getActions(): array
    {
        return [];
        return [Action::make('Export to PDF')->label(__('lang.export_pdf'))
            ->action('exportToPdf')
            ->color('success')];
    }


    protected function getViewData(): array
    {
        $filters   = $this->extractFilterValues();
        $branchIds = $this->resolveResellerBranchIds($filters['branch_ids']);
        $data      = $this->fetchReportData($filters, $branchIds);
        $totals    = $this->buildReportTotals($data);

        return [
            'report_data'    => $data,
            'product_id'     => $filters['product_id'],
            'start_date'     => $filters['start_date'],
            'end_date'       => $filters['end_date'],
            'branch'         => null,
            'total_quantity' => $totals['total_quantity'],
            'total_price'    => $totals['total_price'],
        ];
    }

    private function extractFilterValues(): array
    {
        $tableFilters = $this->getTable()->getFilters();

        return [
            'branch_ids' => $tableFilters['branch_id']->getState()['values'] ?? [],
            'start_date' => $tableFilters['date']->getState()['start_date'] ?? null,
            'end_date'   => $tableFilters['date']->getState()['end_date'] ?? null,
            'product_id' => $tableFilters['product_id']->getState()['value'] ?? null,
        ];
    }

    private function resolveResellerBranchIds(array $selectedBranchIds): array|\Illuminate\Support\Collection
    {
        if (count($selectedBranchIds) > 0) {
            return $selectedBranchIds;
        }

        return Branch::whereIn('type', [Branch::TYPE_RESELLER])
            ->active()
            ->pluck('id');
    }

    private function fetchReportData(array $filters, array|\Illuminate\Support\Collection $branchIds): array
    {
        return app(ProductRepository::class)->getReportDataFromTransactionsV2(
            $filters['product_id'],
            $filters['start_date'],
            $filters['end_date'],
            $branchIds
        );
    }

    private function buildReportTotals(array $reportData): array
    {
        return app(ResellerDeliveryOrderTotalsCalculator::class)->calculate($reportData);
    }

    public function exportToPdf()
    {

        $data = $this->getViewData();

        $data = [
            'report_data' => $data['report_data'],
            'product_id' => $data['product_id'],
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'total_quantity' => $data['total_quantity'],
            'total_price' => $data['total_price'],
        ];

        $pdf = PDF::loadView('export.reports.report-product-quantities', $data);

        return response()
            ->streamDownload(function () use ($pdf) {
                $pdf->stream("report-product-quantities" . '.pdf');
            }, "report-product-quantities" . '.pdf');
    }
}
