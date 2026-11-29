<?php

namespace App\Services\HR\Dashboard;

use App\DTOs\HR\Dashboard\DashboardFilterDTO;
use Illuminate\Support\Facades\Cache;

/**
 * Manages TTL-based caching and cache warming for the HR Dashboard.
 */
class DashboardCacheService
{
    /**
     * Cache lifetime (seconds): 35 minutes to bridge the 30-minute scheduled warmup interval.
     */
    public const CACHE_TTL_SECONDS = 2100;

    public function __construct(
        private readonly DashboardCacheKeyBuilder $keyBuilder
    ) {}

    /**
     * Retrieve the cached HR dashboard payload or compute and store it on cache miss.
     *
     * @param  callable(): array  $resolver
     */
    public function rememberDashboard(DashboardFilterDTO $dto, callable $resolver): array
    {
        $cacheKey = $this->keyBuilder->forDashboard($dto);

        return Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, $resolver);
    }

    /**
     * Compute and store a fresh dashboard cache entry for the given filter and scope.
     *
     * @param  callable(): array  $resolver
     */
    public function warmDashboard(
        DashboardFilterDTO $dto,
        callable $resolver,
        ?string $scope = null
    ): array {
        $cacheKey = $this->keyBuilder->forDashboard($dto, $scope);
        $data = $resolver();

        Cache::put($cacheKey, $data, self::CACHE_TTL_SECONDS);

        return $data;
    }
}
