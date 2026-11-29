<?php

declare(strict_types=1);

namespace Tests\Unit\HR;

use App\DTOs\HR\Dashboard\DashboardFilterDTO;
use App\Services\HR\Dashboard\DashboardCacheKeyBuilder;
use App\Services\HR\Dashboard\DashboardCacheService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class DashboardCacheServiceTest extends TestCase
{
    private DashboardCacheKeyBuilder $keyBuilder;

    private DashboardCacheService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->keyBuilder = new DashboardCacheKeyBuilder;
        $this->service = new DashboardCacheService($this->keyBuilder);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Cache::flush();

        parent::tearDown();
    }

    public function test_remember_dashboard_caches_result_and_avoids_recomputation(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-10 10:00:00'));

        $dto = new DashboardFilterDTO(null, null);
        $calls = 0;

        $first = $this->service->rememberDashboard($dto, function () use (&$calls): array {
            $calls++;

            return ['version' => $calls];
        });

        $second = $this->service->rememberDashboard($dto, function () use (&$calls): array {
            $calls++;

            return ['version' => $calls];
        });

        $this->assertSame(['version' => 1], $first);
        $this->assertSame(['version' => 1], $second);
        $this->assertSame(1, $calls);
    }

    public function test_warm_dashboard_populates_cache_for_immediate_hit(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-10 10:00:00'));

        $dto = new DashboardFilterDTO(null, null);
        $warmed = $this->service->warmDashboard(
            $dto,
            fn (): array => ['warmed' => true],
            DashboardCacheKeyBuilder::SCOPE_ALL
        );

        $this->assertSame(['warmed' => true], $warmed);

        $resolverCalled = false;
        $result = $this->service->rememberDashboard($dto, function () use (&$resolverCalled): array {
            $resolverCalled = true;

            return ['warmed' => false];
        });

        $this->assertSame(['warmed' => true], $result);
        $this->assertFalse($resolverCalled);
    }

    public function test_dashboard_cache_expires_after_ttl_and_rolls_over_next_day(): void
    {
        $this->assertSame(2100, DashboardCacheService::CACHE_TTL_SECONDS);

        Carbon::setTestNow(Carbon::parse('2026-03-10 08:00:00'));

        $dto = new DashboardFilterDTO(null, null);
        $this->service->warmDashboard($dto, fn (): array => ['version' => 1], DashboardCacheKeyBuilder::SCOPE_ALL);

        // Within 35-minute TTL (at +25m): immediate cache hit
        Carbon::setTestNow(Carbon::parse('2026-03-10 08:25:00'));
        $cachedResponse = $this->service->rememberDashboard($dto, fn (): array => ['version' => 2]);
        $this->assertSame(['version' => 1], $cachedResponse);

        // Past 35-minute TTL (at +35m 1s): entry expires and recomputes
        Carbon::setTestNow(Carbon::parse('2026-03-10 08:35:01'));
        $expiredResponse = $this->service->rememberDashboard($dto, fn (): array => ['version' => 3]);
        $this->assertSame(['version' => 3], $expiredResponse);

        // Next calendar day cleanly resolves a distinct date-scoped key
        Carbon::setTestNow(Carbon::parse('2026-03-11 08:00:00'));
        $nextDayResponse = $this->service->rememberDashboard($dto, fn (): array => ['version' => 4]);
        $this->assertSame(['version' => 4], $nextDayResponse);
    }

    public function test_dashboard_caching_and_warmup_work_end_to_end_on_real_file_cache_store(): void
    {
        $previousDefault = Cache::getDefaultDriver();
        $dto = new DashboardFilterDTO(987654, null);

        try {
            Cache::setDefaultDriver('file');
            Carbon::setTestNow(Carbon::parse('2026-03-10 08:00:00'));

            $key = $this->keyBuilder->forDashboard($dto, DashboardCacheKeyBuilder::SCOPE_ALL);
            Cache::forget($key);

            // Warm into real serialized FileStore
            $this->service->warmDashboard($dto, fn (): array => ['version' => 1], DashboardCacheKeyBuilder::SCOPE_ALL);
            $this->assertSame(['version' => 1], $this->service->rememberDashboard($dto, fn (): array => ['version' => 99]));

            // Expire after TTL on FileStore -> recomputes and stores new value
            Carbon::setTestNow(Carbon::parse('2026-03-10 08:36:00'));
            $this->assertSame(['version' => 2], $this->service->rememberDashboard($dto, fn (): array => ['version' => 2]));
            $this->assertSame(['version' => 2], $this->service->rememberDashboard($dto, fn (): array => ['version' => 3]));

            Cache::forget($key);
        } finally {
            Cache::setDefaultDriver($previousDefault);
        }
    }
}
