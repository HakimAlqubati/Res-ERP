<?php

namespace App\Filament\Clusters\HRAttenanceCluster\Resources;

use App\Filament\Clusters\HRAttenanceCluster;
use App\Filament\Clusters\HRAttenanceCluster\Resources\EmployeeOvertimeResource\Pages;
use App\Filament\Clusters\HRAttenanceCluster\Resources\EmployeeOvertimeResource\Schema\EmployeeOvertimeForm;
use App\Filament\Clusters\HRAttenanceCluster\Resources\EmployeeOvertimeResource\Tables\EmployeeOvertimeTable;
use App\Models\EmployeeOvertime;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class EmployeeOvertimeResource extends Resource
{
    protected static ?string $model = EmployeeOvertime::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::Clock;

    protected static ?string $cluster = HRAttenanceCluster::class;

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;

    public static function getModelLabel(): string
    {
        return isStuff() ? __('lang.my_overtime') : __('lang.staff_overtime');
    }

    public static function getPluralLabel(): ?string
    {
        return isStuff() ? __('lang.my_overtime') : __('lang.staff_overtime');
    }

    public static function getNavigationLabel(): string
    {
        return isStuff() ? __('lang.my_overtime') : __('lang.staff_overtime');
    }

    protected static ?int $navigationSort = 5;

    public static function form(Schema $schema): Schema
    {
        return EmployeeOvertimeForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return EmployeeOvertimeTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEmployeeOvertimes::route('/'),
            'create' => Pages\CreateEmployeeOvertime::route('/create'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        return '('.static::getEloquentQuery()
            ->withoutTrashed()
            ->pending()
            ->count().') Pending';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with([
                'approvalSteps.approverUser:id,name',
                'approvalSteps.approverEmployee:id,name',
                'approvalSteps.approverRole:id,name',
            ])
            ->forBranchManager()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }

    public static function canViewAny(): bool
    {
        if (static::hasAssignedOvertimeApprovalSteps()) {
            return true;
        }

        return parent::canViewAny();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    private static function hasAssignedOvertimeApprovalSteps(): bool
    {
        return auth()->check()
            && \App\Modules\HR\ApprovalPolicies\Models\ApprovalStep::userHasAssignedSteps(auth()->user(), static::$model);
    }

    public static function canCreate(): bool
    {
        if (isSystemManager() || isSuperAdmin() || isBranchManager()) {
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

    public static function canDelete(Model $record): bool
    {
        if (isSuperAdmin()) {
            return true;
        }

        return false;
    }

    public static function canDeleteAny(): bool
    {
        if (isSuperAdmin()) {
            return true;
        }

        return false;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return Color::Orange;
    }
}
