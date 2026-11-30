<?php

namespace App\Filament\Pages;

use App\Filament\Clusters\HRSalaryCluster;
use App\Filament\Clusters\HRSalaryCluster\Resources\PayrollResource;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page as ResourcePage;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PayrollLinks extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $slug = 'payroll-links';

    protected string $view = 'filament.pages.payroll-links';

    private const BADGE_CACHE_TTL_HOURS = 6;

    public static function getNavigationLabel(): string
    {
        return __('lang.payroll');
    }

    public function getTitle(): string|Htmlable
    {
        return __('lang.payroll');
    }

    public static function getNavigationBadge(): ?string
    {
        return static::getCachedComponentBadge(PayrollResource::class);
    }

    public static function getNavigationItemActiveRoutePattern(): string|array
    {
        return [
            static::getRouteName(),
            HRSalaryCluster::getNavigationItemActiveRoutePattern(),
        ];
    }

    /**
     * Build the ordered list of accessible Payroll cluster resources and pages.
     *
     * @return array<int, array{title: string, icon: string|\BackedEnum|null, url: string, badge: ?string, sort: int}>
     */
    public function getPayrollLinks(): array
    {
        $links = [];

        foreach (HRSalaryCluster::getClusteredComponents() as $component) {
            if ($component === static::class) {
                continue;
            }

            if (! $component::shouldRegisterNavigation() || ! $component::canAccess()) {
                continue;
            }

            $links[] = [
                'title' => $component::getNavigationLabel(),
                'icon' => $component::getNavigationIcon(),
                'url' => $component::getUrl(),
                'badge' => static::getCachedComponentBadge($component),
                'sort' => $component::getNavigationSort() ?? PHP_INT_MAX,
            ];
        }

        usort($links, function (array $a, array $b): int {
            return $a['sort'] <=> $b['sort']
                ?: strcmp((string) $a['title'], (string) $b['title']);
        });

        return $links;
    }

    /**
     * Resolve and cache a cluster component's navigation badge per tenant and user scope.
     */
    public static function getCachedComponentBadge(string $component): ?string
    {
        if (! method_exists($component, 'getNavigationBadge')) {
            return null;
        }

        $tenantDb = DB::connection()->getDatabaseName();
        $version = (int) Cache::get(static::badgeVersionCacheKey($tenantDb), 1);
        $userId = auth()->id() ?? 'guest';
        $cacheKey = sprintf(
            'payroll_links_badge_%s_v%d_%s_u%s',
            $tenantDb,
            $version,
            md5($component),
            $userId
        );

        return Cache::remember(
            $cacheKey,
            now()->addHours(self::BADGE_CACHE_TTL_HOURS),
            static function () use ($component): ?string {
                $badge = $component::getNavigationBadge();

                return filled($badge) ? (string) $badge : null;
            }
        );
    }

    /**
     * Invalidate all cached payroll link badges for the current tenant database.
     */
    public static function clearBadgeCache(): void
    {
        $tenantDb = DB::connection()->getDatabaseName();
        $versionKey = static::badgeVersionCacheKey($tenantDb);
        $currentVersion = (int) Cache::get($versionKey, 1);

        Cache::forever($versionKey, $currentVersion + 1);
    }

    private static function badgeVersionCacheKey(string $tenantDb): string
    {
        return "payroll_links_badge_version_{$tenantDb}";
    }

    /**
     * Render a centralized Back button for HRSalaryCluster pages via Filament's header actions hook.
     *
     * @param  array<int, string>  $scopes
     */
    public static function renderClusterBackAction(array $scopes): string
    {
        $pageClass = $scopes[0] ?? null;

        if (! is_string($pageClass) || ! class_exists($pageClass) || $pageClass === static::class || $pageClass === HRSalaryCluster::class) {
            return '';
        }

        if (! method_exists($pageClass, 'getCluster') || $pageClass::getCluster() !== HRSalaryCluster::class) {
            return '';
        }

        $isResourcePage = is_subclass_of($pageClass, ResourcePage::class);

        if ($isResourcePage && (is_subclass_of($pageClass, CreateRecord::class) || is_subclass_of($pageClass, EditRecord::class))) {
            return '';
        }

        $backUrl = (! $isResourcePage || is_subclass_of($pageClass, ListRecords::class))
            ? static::getUrl()
            : $pageClass::getResource()::getUrl('index');

        return Action::make('back_to_payroll_links')
            ->label(__('Back'))
            ->url($backUrl)
            ->color('gray')
            ->icon('heroicon-o-arrow-left')
            ->toHtml();
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        return isSuperAdmin() || isSystemManager() || isBranchManager() || isFinanceManager();
    }
}
