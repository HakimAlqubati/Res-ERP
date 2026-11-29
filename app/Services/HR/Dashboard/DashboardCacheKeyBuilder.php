<?php

namespace App\Services\HR\Dashboard;

use App\DTOs\HR\Dashboard\DashboardFilterDTO;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Multitenancy\Contracts\IsTenant;

/**
 * Builds deterministic, tenant- and permission-scoped cache keys for the HR dashboard.
 */
class DashboardCacheKeyBuilder
{
    public const SCOPE_ALL = 'all';

    private const PREFIX = 'hr_dashboard';

    /**
     * Resolve the current tenant database identifier for key isolation.
     */
    public function resolveTenantIdentifier(): string
    {
        $tenantDatabase = app(IsTenant::class)::current()?->database;

        if (is_string($tenantDatabase) && $tenantDatabase !== '') {
            return $tenantDatabase;
        }

        $defaultConnection = DB::getDefaultConnection();

        if (is_array(config("database.connections.{$defaultConnection}"))) {
            return DB::connection($defaultConnection)->getDatabaseName() ?: 'default';
        }

        return 'default';
    }

    /**
     * Resolve the canonical permission scope key mirroring BranchScope::scopeForBranchManager
     * and BranchScope::scopeForEmployee so users with different visibility never share cache.
     */
    public function resolvePermissionScope(): string
    {
        if (! auth()->check()) {
            return self::SCOPE_ALL;
        }

        $bmAxis = $this->resolveBranchManagerScopeAxis();
        $empAxis = $this->resolveEmployeeScopeAxis();

        if ($bmAxis === 'none' && $empAxis === 'none') {
            return self::SCOPE_ALL;
        }

        return "bm_{$bmAxis}_emp_{$empAxis}";
    }

    /**
     * Build the cache key for the full HR dashboard payload.
     */
    public function forDashboard(
        DashboardFilterDTO $dto,
        ?string $scope = null,
        ?Carbon $referenceDate = null
    ): string {
        $tenant = $this->resolveTenantIdentifier();
        $scopeKey = $scope ?? $this->resolvePermissionScope();
        $branchKey = $this->formatBranchKey($dto->branchId);

        if ($dto->dateTime !== null) {
            $timeKey = 'at_'.$dto->dateTime->format('Y-m-d_Hi');
        } else {
            $dateStr = ($referenceDate ?? Carbon::today())->toDateString();
            $timeKey = "live_{$dateStr}";
        }

        return self::PREFIX.":v1:{$tenant}:{$scopeKey}:b_{$branchKey}:{$timeKey}";
    }

    /**
     * Normalize positive branch IDs to string keys and non-positive/null values to 'all'.
     */
    private function formatBranchKey(?int $branchId): string
    {
        return ($branchId !== null && $branchId > 0) ? (string) $branchId : 'all';
    }

    /**
     * Mirror BranchScope::scopeForBranchManager() role precedence.
     */
    private function resolveBranchManagerScopeAxis(): string
    {
        if (isSuperAdmin() || isSystemManager() || isFinanceManager()) {
            return 'none';
        }

        if (isBranchManager()) {
            return 'b'.(int) (auth()->user()?->branch_id ?? 0);
        }

        if (isStuff()) {
            return 'e'.(int) (auth()->user()?->employee?->id ?? 0);
        }

        return 'none';
    }

    /**
     * Mirror BranchScope::scopeForEmployee() role precedence.
     */
    private function resolveEmployeeScopeAxis(): string
    {
        if (isSuperAdmin() || isSystemManager() || isBranchManager()) {
            return 'none';
        }

        if (isStuff() || isStoreManager()) {
            return 'e'.(int) (auth()->user()?->employee?->id ?? 0);
        }

        return 'none';
    }
}
