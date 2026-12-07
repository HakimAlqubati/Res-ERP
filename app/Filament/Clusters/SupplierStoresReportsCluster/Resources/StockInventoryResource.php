<?php

namespace App\Filament\Clusters\SupplierStoresReportsCluster\Resources;

use App\Exports\StocktakeTemplate\StocktakeTemplateExport;
use App\Filament\Clusters\InventoryManagementCluster;
use App\Filament\Clusters\SupplierStoresReportsCluster\Resources\StockInventoryResource\Pages\CreateStockInventory;
use App\Filament\Clusters\SupplierStoresReportsCluster\Resources\StockInventoryResource\Pages\EditStockInventory;
use App\Filament\Clusters\SupplierStoresReportsCluster\Resources\StockInventoryResource\Pages\ListStockInventories;
use App\Filament\Clusters\SupplierStoresReportsCluster\Resources\StockInventoryResource\Pages\ViewStockInventory;
use App\Filament\Clusters\SupplierStoresReportsCluster\Resources\StockInventoryResource\Pages\StockInventoryValueDetails;
use App\Filament\Clusters\SupplierStoresReportsCluster\Resources\StockInventoryResource\RelationManagers\DetailsRelationManager;
use App\Filament\Clusters\SupplierStoresReportsCluster\Resources\StockInventoryResource\Schemas\StockInventoryForm;
use App\Filament\Clusters\SupplierStoresReportsCluster\Resources\StockInventoryResource\Tables\StockInventoryTable;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockInventory;
use App\Models\Store;
use App\Models\UnitPrice;
use App\Services\MultiProductsInventoryService;
use App\Services\Stock\StockInventory\Exceptions\StocktakeExcelImportException;
use App\Services\Stock\StockInventory\StocktakeExcelImportService;
use Carbon\Carbon;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Pages\Page;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Colors\Color;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

class StockInventoryResource extends Resource
{
    protected static ?string $model = StockInventory::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static ?string $cluster = InventoryManagementCluster::class;

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;

    protected static ?int $navigationSort = 9;

    public static function getNavigationLabel(): string
    {
        return 'Stocktakes';
    }

    public static function getPluralLabel(): ?string
    {
        return 'Stocktakes';
    }

    protected static ?string $pluralLabel = 'Stocktake';

    public static function getModelLabel(): string
    {
        return 'Stocktake';
    }

    public static function form(Schema $schema): Schema
    {

        return StockInventoryForm::configure($schema);
    }

    public static function table(Table $table): Table
    {

        return StockInventoryTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            DetailsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index'         => ListStockInventories::route('/'),
            // 'new-create' => StockInventoryReactPage::route('/new-create'),
            'create'        => CreateStockInventory::route('/create'),
            'edit'          => EditStockInventory::route('/{record}/edit'),
            'view'          => ViewStockInventory::route('/{record}'),
            'value-details' => StockInventoryValueDetails::route('/{record}/value-details'),
        ];
    }

    public static function getRecordSubNavigation(Page $page): array
    {
        return $page->generateNavigationItems([
            ListStockInventories::class,
            CreateStockInventory::class,
            // Pages\EditStockInventory::class,
        ]);
    }

    public static function getEloquentQuery(): Builder
    {
        $query = static::getModel()::query();

        if (
            static::isScopedToTenant() &&
            ($tenant = Filament::getTenant())
        ) {
            static::scopeEloquentQueryToTenant($query, $tenant);
        }

        return $query;
    }

    public static function getNavigationBadge(): ?string
    {
        return static::getModel()::count();
    }

    public static function getDifference($remaningQty, $physicalQty)
    {
        $remaningQty = (float) $remaningQty;
        $physicalQty = (float) $physicalQty;
        if ($physicalQty === 0) {
            return 0;
        }
        // dd($remaningQty,$physicalQty);
        $difference = round($physicalQty - $remaningQty, 4) + 0.0;

        return $difference;
    }

    public static function canDeleteAny(): bool
    {
        if (isSuperAdmin()) {
            return true;
        }

        return false;
    }

    public static function canForceDelete(Model $record): bool
    {
        if (isSuperAdmin()) {
            return true;
        }

        return false;
    }

    public static function canForceDeleteAny(): bool
    {
        if (isSuperAdmin()) {
            return true;
        }

        return false;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return Color::Green;
    }

    public static function getProductUnits($productId)
    {
        $product = Product::find($productId);
        if (! $product) {
            return collect();
        }

        return $product->supplyOutUnitPrices ?? collect();
    }

    public static function handleUnitSelection(callable $set, callable $get, $unitId)
    {
        $productId = $get('product_id');
        $start = microtime(true);
        if (! $productId || ! $unitId) {
            return;
        }

        $unitPrice = UnitPrice::where('product_id', $productId)
            ->where('unit_id', $unitId)
            ->first();

        $packageSize = ((float) ($unitPrice->package_size ?? 0)) + 0.0;
        $remaningQty = app(\App\Services\Inventory\InventoryBalanceService::class)->getRemainingForProductUnitAsOfDate(
            (int) $get('../../store_id'),
            (int) $productId,
            (int) $unitId,
            $get('../../inventory_date') ?: now()->toDateString(),
            $packageSize > 0 ? $packageSize : null
        );
        $physicalQty = max(0.0, $remaningQty);

        $set('system_quantity', $remaningQty);
        $set('physical_quantity', $physicalQty);
        $difference = static::getDifference($remaningQty, $physicalQty);
        $set('difference', $difference);
        $set('package_size', $packageSize);
        // Stop timing and calculate duration
        $end = microtime(true);
        $duration = $end - $start;
        $seconds = floor($duration);
        $milliseconds = round(($duration - $seconds) * 1000, 2);
        // showSuccessNotifiMessage('( '. $seconds.'Seconds ) ('. $milliseconds .' Milliseconds)');

    }

    public static function canCreate(): bool
    {
        if (isSuperAdmin() || isSystemManager()) {
            return true;
        }

        return false;
    }

    public static function canEdit(Model $record): bool
    {
        if (isSuperAdmin() || isSystemManager()) {
            return true;
        }

        return false;
    }

    public static function canViewAny(): bool
    {
        if (isSuperAdmin() || isSystemManager() || isFinanceManager()) {
            return true;
        }

        return false;
    }

    /**
     * Reusable Filament Action to export an official signed Excel stocktake template.
     * Can be placed in ListStockInventories, CreateStockInventory, or any other page.
     *
     * @param  (Closure(): array{store_id?: int|null, inventory_date?: string|null, category_id?: int|null, unit_size_preference?: string|null})|null  $defaultsResolver
     */
    public static function exportExcelTemplateAction(?Closure $defaultsResolver = null): Action
    {
        $resolveDefault = static function (string $key, mixed $fallback) use ($defaultsResolver): mixed {
            if ($defaultsResolver === null) {
                return $fallback;
            }

            $defaults = $defaultsResolver();

            return $defaults[$key] ?? $fallback;
        };

        return Action::make('export_stocktake_excel_template')
            ->label('Export Excel Template')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('info')
            ->modalHeading('Export Stocktake Excel Template')
            ->modalSubmitActionLabel('Download Excel')
            ->schema([
                Grid::make(2)->schema([
                    DatePicker::make('inventory_date')
                        ->label('Inventory Date')
                        ->default(fn () => $resolveDefault('inventory_date', Carbon::now()->toDateString()))
                        ->maxDate(now())
                        ->required(),

                    Select::make('store_id')
                        ->label('Store')
                        ->default(fn () => $resolveDefault('store_id', getDefaultStore()))
                        ->options(fn () => Store::active()->withManagedStores()->pluck('name', 'id'))
                        ->searchable()
                        ->required(),

                    Select::make('category_id')
                        ->label('Category')
                        ->default(fn () => $resolveDefault('category_id', null))
                        ->options(fn () => Category::active()->notForPos()->pluck('name', 'id'))
                        ->placeholder('All Categories')
                        ->searchable(),

                    ToggleButtons::make('unit_size_preference')
                        ->label('Default Unit')
                        ->options([
                            'largest'  => 'Largest',
                            'smallest' => 'Smallest',
                        ])
                        ->icons([
                            'largest'  => 'heroicon-o-arrow-up-circle',
                            'smallest' => 'heroicon-o-arrow-down-circle',
                        ])
                        ->default(fn () => $resolveDefault('unit_size_preference', 'smallest'))
                        ->inline()
                        ->required(),

                    Toggle::make('blind_count')
                        ->label('Blind Count (Hide System Qty)')
                        ->helperText('When enabled, System Qty is excluded from the exported Excel sheet.')
                        ->default(false)
                        ->columnSpanFull(),
                ]),
            ])
            ->action(function (array $data) {
                $storeId        = (int) $data['store_id'];
                $inventoryDate  = Carbon::parse($data['inventory_date'])->toDateString();
                $categoryId     = ! empty($data['category_id']) ? (int) $data['category_id'] : null;
                $unitPreference = (string) ($data['unit_size_preference'] ?? 'smallest');
                $blindCount     = (bool) ($data['blind_count'] ?? false);

                $filename = "stocktake_template_store_{$storeId}_{$inventoryDate}.xlsx";

                return Excel::download(
                    new StocktakeTemplateExport(
                        storeId: $storeId,
                        inventoryDate: $inventoryDate,
                        categoryId: $categoryId,
                        unitPreference: $unitPreference,
                        blindCount: $blindCount,
                    ),
                    $filename
                );
            });
    }

    /**
     * Reusable Filament Action to import an official system-exported stocktake Excel template.
     *
     * @param  Closure(): array{store_id: int, inventory_date: string}  $contextResolver
     * @param  Closure(\App\Services\Stock\StockInventory\DTOs\StocktakeImportResult): void  $onImported
     */
    public static function importExcelTemplateAction(Closure $contextResolver, Closure $onImported): Action
    {
        return Action::make('import_stocktake_excel_template')
            ->label('Import Excel')
            ->icon('heroicon-o-arrow-up-tray')
            ->color('primary')
            ->modalHeading('Import Stocktake from Excel')
            ->modalDescription('Upload an official Excel template exported from this system. The selected store must match the exported template.')
            ->modalSubmitActionLabel('Import')
            ->schema([
                FileUpload::make('file')
                    ->label('Stocktake Excel File (.xlsx)')
                    ->storeFiles(false)
                    ->rules(['extensions:xlsx'])
                    ->required(),

                Radio::make('empty_rows_policy')
                    ->label('Empty Physical Qty Handling')
                    ->options([
                        StocktakeExcelImportService::EMPTY_POLICY_SKIP => 'Skip empty rows (recommended for partial counts)',
                        StocktakeExcelImportService::EMPTY_POLICY_FAIL => 'Fail import if any Physical Qty cell is empty',
                    ])
                    ->default(StocktakeExcelImportService::EMPTY_POLICY_SKIP)
                    ->required(),
            ])
            ->action(function (array $data) use ($contextResolver, $onImported): void {
                $context       = $contextResolver();
                $storeId       = (int) ($context['store_id'] ?? 0);
                $inventoryDate = (string) ($context['inventory_date'] ?: now()->toDateString());
                $emptyPolicy   = (string) ($data['empty_rows_policy'] ?? StocktakeExcelImportService::EMPTY_POLICY_SKIP);

                try {
                    $filePath = static::resolveUploadedExcelPath($data['file'] ?? null);

                    $result = app(StocktakeExcelImportService::class)->import(
                        filePath: $filePath,
                        expectedStoreId: $storeId,
                        inventoryDate: $inventoryDate,
                        emptyRowsPolicy: $emptyPolicy,
                    );

                    $onImported($result);

                    Notification::make()
                        ->title('Stocktake Imported Successfully')
                        ->body($result->summaryMessage())
                        ->success()
                        ->send();
                } catch (StocktakeExcelImportException $e) {
                    Notification::make()
                        ->title('Excel Import Rejected')
                        ->body($e->formattedErrors())
                        ->danger()
                        ->persistent()
                        ->send();
                } catch (Throwable $e) {
                    Notification::make()
                        ->title('Excel Import Failed')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    /**
     * Resolve a local readable path from a Filament FileUpload state value.
     */
    private static function resolveUploadedExcelPath(mixed $uploadedFile): string
    {
        if (is_array($uploadedFile)) {
            $uploadedFile = array_values($uploadedFile)[0] ?? null;
        }

        if ($uploadedFile instanceof TemporaryUploadedFile || $uploadedFile instanceof UploadedFile) {
            $realPath = $uploadedFile->getRealPath();
            if ($realPath && is_file($realPath)) {
                return $realPath;
            }
        }

        if (is_string($uploadedFile) && $uploadedFile !== '') {
            if (is_file($uploadedFile)) {
                return $uploadedFile;
            }

            foreach (['local', 'public'] as $disk) {
                if (Storage::disk($disk)->exists($uploadedFile)) {
                    return Storage::disk($disk)->path($uploadedFile);
                }
            }
        }

        throw new StocktakeExcelImportException('Could not locate the uploaded Excel file.');
    }
}
