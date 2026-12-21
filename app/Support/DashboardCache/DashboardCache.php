<?php

namespace App\Support\DashboardCache;

use App\Models\CustomTenantModel;
use Illuminate\Support\Facades\Cache;

/**
 * Shared cache for heavy dashboards.
 * Data is prepared by the dashboards:warm-cache job, so users get it instantly.
 */
class DashboardCache
{
    public static function get(WarmableDashboard $dashboard, array $params = []): array
    {
        if (! config('dashboard_cache.enabled')) {
            return $dashboard->build($params);
        }

        return Cache::remember(
            self::key($dashboard, $params),
            self::ttl(),
            fn () => $dashboard->build($params)
        );
    }

    /** Rebuild and store, used by the cron job. */
    public static function refresh(WarmableDashboard $dashboard, array $params = []): void
    {
        Cache::put(self::key($dashboard, $params), $dashboard->build($params), self::ttl());
    }

    public static function forget(WarmableDashboard $dashboard, array $params = []): void
    {
        Cache::forget(self::key($dashboard, $params));
    }

    /** Dashboards registered in config/dashboard_cache.php */
    public static function dashboards(): array
    {
        return array_map(fn ($class) => app($class), config('dashboard_cache.dashboards', []));
    }

    public static function everyHours(): int
    {
        return max(1, min(23, (int) config('dashboard_cache.every_hours', 2)));
    }

    public static function ttl(): int
    {
        // Lives a bit longer than the refresh interval, so it never expires between runs.
        return (self::everyHours() * 60 + 30) * 60;
    }

    private static function key(WarmableDashboard $dashboard, array $params): string
    {
        ksort($params);

        // Tenant id is added by hand because the file cache ignores the tenant prefix.
        $tenant = CustomTenantModel::current()?->id ?? 'central';

        return implode(':', [
            'dashboard',
            $tenant,
            $dashboard->name(),
            now()->toDateString(), // new day = new cache, never show yesterday as today
            self::audience(),
            md5(json_encode($params)),
        ]);
    }

    /**
     * Admins and the cron job see everything, so they share one cache.
     * Other users see filtered data, so each one gets their own cache.
     */
    private static function audience(): string
    {
        if (! auth()->check() || isSuperAdmin() || isSystemManager()) {
            return 'all';
        }

        return 'user-' . auth()->id();
    }
}
