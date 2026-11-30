<?php

namespace App\Filament\Resources\OrderResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Actions\Action;
use Throwable;
use Filament\Schemas\Components\Tabs\Tab;
use App\Filament\Resources\OrderResource;
use App\Imports\OrdersImport;
use App\Models\Branch;
use App\Models\Order;
use Filament\Forms\Components\FileUpload;
use Filament\Pages\Actions;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    protected ?array $cachedTabStatusCounts = null;

    public function getTitle(): string
    {
        return __('lang.orders');
    }
    protected function getHeaderActions(): array
    {
        return [
            // CreateAction::make(),
            Action::make('importOrders')
                ->label('Import Orders')
                ->icon('heroicon-o-arrow-up-tray')
                ->schema([
                    FileUpload::make('file')
                        ->label('Upload Excel File')
                        ->required()
                        ->disk('public')
                        ->directory('order_imports')

                    // ->rules(['.xls', '.xlsx'])
                ])
                ->color('success')
                ->action(function (array $data) {
                    $filePath = 'public/' . $data['file'];
                    $import = new OrdersImport();

                    try {
                        Excel::import($import, $filePath);


                        $count = $import->getSuccessfulImportsCount();
                        if ($count > 0) {
                            showSuccessNotifiMessage("✅ Imported {$count} orders successfully.");
                        } else {
                            showWarningNotifiMessage("⚠️ No orders were added. Please check your file format.");
                        }
                    } catch (Throwable $e) {
                        showWarningNotifiMessage('❌ Failed to import orders: ' . $e->getMessage());
                    }
                })->hidden()
        ];
    }

    protected function getTableRecordsPerPageSelectOptions(): array
    {
        return [10, 25, 30, 50];
    }


    /**
     * Fetch order counts grouped by status in a single query (memoized per request).
     */
    protected function getTabStatusCounts(): array
    {
        if ($this->cachedTabStatusCounts !== null) {
            return $this->cachedTabStatusCounts;
        }

        return $this->cachedTabStatusCounts = Order::query()
            ->forBranchManager()
            ->whereHas('branch', function ($query) {
                $query->where('type', '!=', Branch::TYPE_RESELLER);
            })
            ->whereHas('orderDetails')
            ->select('status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /**
     * Define tabs for all delivery statuses.
     */
    public function getTabs(): array
    {
        $statuses = Order::getStatusLabels();
        $countsByStatus = $this->getTabStatusCounts();
        $totalCount = array_sum($countsByStatus);

        // "All Orders" tab
        $tabs = [
            'all' => Tab::make(__('All Orders'))
                ->modifyQueryUsing(fn(Builder $query) => $query) // No filtering
                ->icon('heroicon-o-circle-stack')
                ->badge($totalCount)
                ->badgeColor('gray'),
        ];

        // Add status-based tabs
        foreach ($statuses as $status => $label) {
            $tabs[$status] = Tab::make($label)
                ->modifyQueryUsing(fn(Builder $query) => $query->where('status', $status))
                ->icon(Order::getStatusIcon($status))
                ->badge($countsByStatus[$status] ?? 0)
                ->badgeColor(Order::getBadgeColor($status));
        }

        return $tabs;
    }
}
