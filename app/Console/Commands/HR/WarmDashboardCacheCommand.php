<?php

namespace App\Console\Commands\HR;

use App\Models\CustomTenantModel;
use App\Services\HR\Dashboard\DashboardWarmupService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Spatie\Multitenancy\Models\Tenant;

/**
 * Tenant-aware scheduled command that proactively refreshes the HR Dashboard cache
 * across active tenants so users never experience cold-cache latency.
 */
class WarmDashboardCacheCommand extends Command
{
    protected $signature = 'hr:dashboard:warm-cache
                            {--tenant= : Warm cache only for a specific tenant ID}
                            {--global-only : Warm only the global dashboard view without per-branch views}';

    protected $description = 'Warm HR dashboard cache for active tenants.';

    public function handle(DashboardWarmupService $warmupService): int
    {
        $includeBranches = ! (bool) $this->option('global-only');

        if ($currentTenant = Tenant::current()) {
            return $this->warmSingleTenant($currentTenant, $warmupService, $includeBranches)
                ? self::SUCCESS
                : self::FAILURE;
        }

        $tenants = $this->resolveTargetTenants();

        if ($tenants->isEmpty()) {
            $this->warn('No eligible active tenants found.');

            return self::SUCCESS;
        }

        $this->info("Warming HR dashboard cache for {$tenants->count()} tenant(s)...");

        $failures = 0;

        foreach ($tenants as $tenant) {
            if (! $this->warmTenantWithContext($tenant, $warmupService, $includeBranches)) {
                $failures++;
            }
        }

        $this->info('HR dashboard cache warmup completed.');

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Resolve active tenants with provisioned databases eligible for HR dashboard warming.
     *
     * @return Collection<int, CustomTenantModel>
     */
    private function resolveTargetTenants(): Collection
    {
        $query = CustomTenantModel::query()
            ->where('active', 1)
            ->where('database_created', 1)
            ->whereNotNull('database')
            ->where('database', '!=', '');

        if ($tenantId = $this->option('tenant')) {
            $query->whereKey((int) $tenantId);
        }

        return $query->get()->filter(
            fn (CustomTenantModel $tenant): bool => $this->isHrEnabledTenant($tenant)
        )->values();
    }

    /**
     * Determine whether the tenant has HR enabled (aligned with hideHrForTenant()).
     */
    private function isHrEnabledTenant(CustomTenantModel $tenant): bool
    {
        return $tenant->hasModule(CustomTenantModel::MODULE_HR);
    }

    /**
     * Switch into the tenant context, warm its cache, and always restore context afterwards.
     */
    private function warmTenantWithContext(
        CustomTenantModel $tenant,
        DashboardWarmupService $warmupService,
        bool $includeBranches
    ): bool {
        try {
            $tenant->makeCurrent();

            return $this->warmSingleTenant($tenant, $warmupService, $includeBranches);
        } catch (\Throwable $e) {
            $this->logWarmupFailure($tenant, $e);

            return false;
        } finally {
            Tenant::forgetCurrent();
        }
    }

    /**
     * Execute cache warming inside an already-active tenant context.
     */
    private function warmSingleTenant(
        Tenant $tenant,
        DashboardWarmupService $warmupService,
        bool $includeBranches
    ): bool {
        try {
            $stats = $warmupService->warmCurrentTenant($includeBranches);

            $this->line(
                "  ✔ [{$tenant->name}] warmed global + {$stats['branches_warmed']} branch view(s) in {$stats['duration_ms']}ms"
            );

            return true;
        } catch (\Throwable $e) {
            $this->logWarmupFailure($tenant, $e);

            return false;
        }
    }

    private function logWarmupFailure(Tenant $tenant, \Throwable $e): void
    {
        $this->error("Failed warming tenant [{$tenant->name}]: {$e->getMessage()}");

        Log::error('[WarmDashboardCacheCommand] Failed warming tenant dashboard cache.', [
            'tenant_id' => $tenant->id,
            'tenant_name' => $tenant->name,
            'error' => $e->getMessage(),
        ]);
    }
}
