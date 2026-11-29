<?php

namespace App\Services\HR\Dashboard;

use App\DTOs\HR\Dashboard\DashboardFilterDTO;

/**
 * Warms the HR Dashboard caches (global view and per-branch views) for the currently active tenant.
 */
class DashboardWarmupService
{
    public function __construct(
        private readonly DashboardService $dashboardService,
        private readonly DashboardCacheService $cacheService
    ) {}

    /**
     * Warm dashboard cache for the active tenant.
     *
     * @return array{global_warmed: bool, branches_warmed: int, duration_ms: int}
     */
    public function warmCurrentTenant(bool $includeBranches = true): array
    {
        $startedAt = microtime(true);

        // 1. Warm the global ('all') view first.
        $this->warmScope(new DashboardFilterDTO(branchId: null, dateTime: null));

        $branchesWarmed = 0;

        // 2. Optionally warm per-branch filtered views for active visible branches.
        if ($includeBranches) {
            $branchIds = $this->dashboardService
                ->getVisibleBranches()
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            foreach ($branchIds as $branchId) {
                $this->warmScope(new DashboardFilterDTO(branchId: $branchId, dateTime: null));
                $branchesWarmed++;
            }
        }

        return [
            'global_warmed' => true,
            'branches_warmed' => $branchesWarmed,
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ];
    }

    /**
     * Compute and atomically store a single dashboard filter scope.
     */
    private function warmScope(DashboardFilterDTO $dto): void
    {
        $this->cacheService->warmDashboard(
            $dto,
            fn (): array => $this->dashboardService->getDashboardData($dto),
            DashboardCacheKeyBuilder::SCOPE_ALL
        );
    }
}
