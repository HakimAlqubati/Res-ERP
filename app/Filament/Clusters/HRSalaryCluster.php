<?php

namespace App\Filament\Clusters;

use App\Filament\Pages\PayrollLinks;
use Filament\Clusters\Cluster;

class HRSalaryCluster extends Cluster
{
    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-banknotes';

    protected static bool $shouldRegisterSubNavigation = false;

    public static function getClusterBreadcrumb(): ?string
    {
        return __('lang.hr_salary_cluster');
    }

    public static function getNavigationLabel(): string
    {
        return __('lang.payroll');
    }

    public static function getNavigationBadge(): ?string
    {
        return PayrollLinks::getNavigationBadge();
    }

    public function mount(): void
    {
        $this->redirect(PayrollLinks::getUrl(), navigate: true);
    }
}
