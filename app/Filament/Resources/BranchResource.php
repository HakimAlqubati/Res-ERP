<?php

namespace App\Filament\Resources;

use App\Filament\Resources\BranchResource\Pages\CreateBranch;
use App\Filament\Resources\BranchResource\Pages\EditBranch;
use App\Filament\Resources\BranchResource\Pages\ManageBranches;
use App\Filament\Resources\BranchResource\Pages\ViewBranch;
use App\Filament\Resources\BranchResource\RelationManagers\AreasRelationManager;
use App\Filament\Resources\BranchResource\RelationManagers\EmployeesRelationManager;
use App\Filament\Resources\BranchResource\RelationManagers\EquipmentsRelationManager;
use App\Filament\Resources\BranchResource\RelationManagers\WorkPeriodsRelationManager;
use App\Filament\Resources\BranchResource\Schemas\BranchForm;
use App\Filament\Resources\BranchResource\Tables\BranchTable;
use App\Models\Branch;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Pages\Page;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class BranchResource extends Resource
{
    protected static ?string $model = Branch::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    public static function getNavigationGroup(): ?string
    {
        return __('lang.branches');
    }

      protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;

    public static function getNavigationLabel(): string
    {
        return __('lang.branches');
    }

    public static function getModelLabel(): string
    {
        return __('lang.branch');
    }

    public static function getPluralModelLabel(): string
    {
        return __('lang.branches');
    }

    public static function form(Schema $schema): Schema
    {
        return BranchForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return BranchTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageBranches::route('/'),
            'create' => CreateBranch::route('/create'),
            'edit' => EditBranch::route('/{record}/edit'),
            'view' => ViewBranch::route('/{record}'),
        ];
    }

       public static function getRecordSubNavigation(Page $page): array
    {
        $items = [
            ManageBranches::class,
        ];

        if (static::canCreate()) {
            $items[] = CreateBranch::class;
        }

        $items[] = EditBranch::class;

        return $page->generateNavigationItems($items);
    }
    public static function getNavigationBadge(): ?string
    {
        return static::getModel()::branches()
            ->forBranchManager('id')
            ->count();
    }

    public static function getRelations(): array
    {
        return [
            AreasRelationManager::class,
            WorkPeriodsRelationManager::class,
            EmployeesRelationManager::class,
            EquipmentsRelationManager::class,
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            // ->whereIn('type', [Branch::TYPE_BRANCH])
            ->forBranchManager('id')
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }

    public static function canViewAny(): bool
    {
        if (isSuperAdmin() || isSystemManager() || isBranchManager() || isHR()) {
            return true;
        }

        return false;
    }

    public static function canCreate(): bool
    {
        if (isSuperAdmin() || isSystemManager()) {
            return true;
        }

        return false;
    }

    public static function canDelete(Model $record): bool
    {
        if (isSuperAdmin() || isSystemManager()) {
            return true;
        }

        return false;
    }

    public static function canDeleteAny(): bool
    {
        if (isSuperAdmin() || isSystemManager()) {
            return true;
        }

        return false;
    }

    public static function getGlobalSearchResultsLimit(): int
    {
        return 3;
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['name'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return $record->name;
    }
}
