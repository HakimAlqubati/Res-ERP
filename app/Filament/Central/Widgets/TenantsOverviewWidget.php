<?php

namespace App\Filament\Central\Widgets;

use App\Filament\Central\Resources\TenantInvoices\TenantInvoiceResource;
use App\Filament\Central\Resources\Tenants\TenantResource;
use App\Models\CustomTenantModel;
use App\Models\TenantInvoice;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class TenantsOverviewWidget extends StatsOverviewWidget
{
    protected static bool $isLazy = false;

    protected string $view = 'filament.central.widgets.tenants-overview-widget';

    /**
     * @return array{
     *     totalTenants: int,
     *     activeTenants: int,
     *     inactiveTenants: int,
     *     dailyBackupCount: int,
     *     totalInvoices: int,
     *     unpaidInvoices: int,
     *     totalRate: float,
     *     activeRate: float,
     *     backupRate: float,
     *     invoiceRate: float,
     *     totalTenantsUrl: string,
     *     activeTenantsUrl: string,
     *     dailyBackupsUrl: string,
     *     tenantInvoicesUrl: string,
     * }
     */
    protected function getMetrics(): array
    {
        $totalTenants = CustomTenantModel::count();
        $activeTenants = CustomTenantModel::where('active', true)->count();
        $inactiveTenants = max(0, $totalTenants - $activeTenants);
        $dailyBackupCount = CustomTenantModel::forDailyBackup()->count();
        $totalInvoices = TenantInvoice::count();
        $unpaidInvoices = TenantInvoice::unpaid()->count();

        $totalRate = $totalTenants > 0 ? 100.0 : 0.0;
        $activeRate = $totalTenants > 0
            ? min(100.0, round(($activeTenants / $totalTenants) * 100, 1))
            : 0.0;
        $backupRate = $activeTenants > 0
            ? min(100.0, round(($dailyBackupCount / $activeTenants) * 100, 1))
            : 0.0;
        $invoiceRate = $totalInvoices > 0 ? 100.0 : 0.0;

        return [
            'totalTenants' => $totalTenants,
            'activeTenants' => $activeTenants,
            'inactiveTenants' => $inactiveTenants,
            'dailyBackupCount' => $dailyBackupCount,
            'totalInvoices' => $totalInvoices,
            'unpaidInvoices' => $unpaidInvoices,
            'totalRate' => $totalRate,
            'activeRate' => $activeRate,
            'backupRate' => $backupRate,
            'invoiceRate' => $invoiceRate,
            'totalTenantsUrl' => TenantResource::getUrl('index', isAbsolute: false, panel: 'central'),
            'activeTenantsUrl' => TenantResource::getUrl('index', [
                'filters' => [
                    'active' => ['value' => 1],
                ],
            ], isAbsolute: false, panel: 'central'),
            'dailyBackupsUrl' => TenantResource::getUrl('index', [
                'filters' => [
                    'active' => ['value' => 1],
                    'daily_backup_enabled' => ['value' => 1],
                ],
            ], isAbsolute: false, panel: 'central'),
            'tenantInvoicesUrl' => TenantInvoiceResource::getUrl('index', isAbsolute: false, panel: 'central'),
        ];
    }

    protected function getViewData(): array
    {
        return $this->getMetrics();
    }

    protected function getStats(): array
    {
        $metrics = $this->getMetrics();

        return [
            Stat::make('Total Tenants', (string) $metrics['totalTenants'])
                ->description('All registered tenants on landlord')
                ->descriptionIcon(Heroicon::OutlinedBuildingOffice2)
                ->url($metrics['totalTenantsUrl'])
                ->color('primary'),

            Stat::make('Active Tenants', (string) $metrics['activeTenants'])
                ->description("{$metrics['inactiveTenants']} inactive")
                ->descriptionIcon(Heroicon::OutlinedCheckCircle)
                ->url($metrics['activeTenantsUrl'])
                ->color('primary'),

            Stat::make('Daily Backups Enabled', (string) $metrics['dailyBackupCount'])
                ->description('Active tenants scheduled at 04:00')
                ->descriptionIcon(Heroicon::OutlinedCloudArrowUp)
                ->url($metrics['dailyBackupsUrl'])
                ->color('primary'),

            Stat::make('Tenant Invoices', (string) $metrics['totalInvoices'])
                ->description("{$metrics['unpaidInvoices']} unpaid")
                ->descriptionIcon(Heroicon::OutlinedDocumentText)
                ->url($metrics['tenantInvoicesUrl'])
                ->color('primary'),
        ];
    }
}
