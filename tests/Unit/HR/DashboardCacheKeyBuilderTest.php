<?php

declare(strict_types=1);

namespace Tests\Unit\HR;

use App\DTOs\HR\Dashboard\DashboardFilterDTO;
use App\Models\CustomTenantModel;
use App\Models\User;
use App\Services\HR\Dashboard\DashboardCacheKeyBuilder;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Mockery;
use Spatie\Multitenancy\Contracts\IsTenant;
use Tests\TestCase;

class DashboardCacheKeyBuilderTest extends TestCase
{
    private DashboardCacheKeyBuilder $builder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->builder = new DashboardCacheKeyBuilder;
        app(IsTenant::class)::forgetCurrent();
    }

    protected function tearDown(): void
    {
        Auth::logout();
        Carbon::setTestNow();
        app(IsTenant::class)::forgetCurrent();
        Mockery::close();

        parent::tearDown();
    }

    public function test_resolve_tenant_identifier_prefers_active_tenant_database(): void
    {
        $tenant = new CustomTenantModel;
        $tenant->database = 'tenant_romansiah_unit';
        app()->instance(config('multitenancy.current_tenant_container_key'), $tenant);

        $this->assertSame('tenant_romansiah_unit', $this->builder->resolveTenantIdentifier());
    }

    public function test_resolve_tenant_identifier_falls_back_to_default_when_connection_is_unconfigured(): void
    {
        $previousDefault = Config::get('database.default');
        $previousMysql = Config::get('database.connections.mysql');

        try {
            app(IsTenant::class)::forgetCurrent();
            Config::set('database.default', 'mysql');
            Config::set('database.connections.mysql', null);
            DB::setDefaultConnection('mysql');

            $this->assertSame('default', $this->builder->resolveTenantIdentifier());
        } finally {
            Config::set('database.default', $previousDefault);
            Config::set('database.connections.mysql', $previousMysql);
            DB::setDefaultConnection((string) $previousDefault);
        }
    }

    public function test_unauthenticated_context_resolves_to_all_scope(): void
    {
        Auth::logout();

        $this->assertSame(DashboardCacheKeyBuilder::SCOPE_ALL, $this->builder->resolvePermissionScope());
    }

    public function test_super_admin_resolves_to_all_scope(): void
    {
        $user = $this->mockUserWithRoles(superAdmin: true);
        Auth::setUser($user);

        $this->assertSame(DashboardCacheKeyBuilder::SCOPE_ALL, $this->builder->resolvePermissionScope());
    }

    public function test_branch_manager_resolves_to_branch_isolated_scope(): void
    {
        $user = $this->mockUserWithRoles(branchManager: true, branchId: 7);
        Auth::setUser($user);

        $this->assertSame('bm_b7_emp_none', $this->builder->resolvePermissionScope());
    }

    public function test_staff_user_resolves_to_employee_isolated_scope(): void
    {
        $user = $this->mockUserWithRoles(stuff: true, employeeId: 55);
        Auth::setUser($user);

        $this->assertSame('bm_e55_emp_e55', $this->builder->resolvePermissionScope());
    }

    public function test_finance_manager_without_admin_or_bm_resolves_to_store_manager_employee_scope(): void
    {
        // User::isStoreManager() returns true for FinanceManager, so BranchScope::scopeForEmployee filters by employee_id
        $user = $this->mockUserWithRoles(financeManager: true, storeManager: true, employeeId: 42);
        Auth::setUser($user);

        $this->assertSame('bm_none_emp_e42', $this->builder->resolvePermissionScope());
    }

    public function test_dashboard_key_varies_by_branch_filter_and_datetime(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-10 11:30:00'));

        $liveAll = $this->builder->forDashboard(new DashboardFilterDTO(null, null), DashboardCacheKeyBuilder::SCOPE_ALL);
        $liveBranch5 = $this->builder->forDashboard(new DashboardFilterDTO(5, null), DashboardCacheKeyBuilder::SCOPE_ALL);
        $customTime = $this->builder->forDashboard(
            new DashboardFilterDTO(null, Carbon::parse('2026-03-08 09:15:00')),
            DashboardCacheKeyBuilder::SCOPE_ALL
        );

        $this->assertStringContainsString(':all:b_all:live_2026-03-10', $liveAll);
        $this->assertStringContainsString(':all:b_5:live_2026-03-10', $liveBranch5);
        $this->assertStringContainsString(':all:b_all:at_2026-03-08_0915', $customTime);
        $this->assertNotSame($liveAll, $liveBranch5);
        $this->assertNotSame($liveAll, $customTime);
    }

    public function test_non_positive_branch_ids_normalize_to_all_in_cache_keys(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-10 11:30:00'));

        $nullDashboardKey = $this->builder->forDashboard(new DashboardFilterDTO(null, null), DashboardCacheKeyBuilder::SCOPE_ALL);
        $zeroDashboardKey = $this->builder->forDashboard(new DashboardFilterDTO(0, null), DashboardCacheKeyBuilder::SCOPE_ALL);
        $negativeDashboardKey = $this->builder->forDashboard(new DashboardFilterDTO(-5, null), DashboardCacheKeyBuilder::SCOPE_ALL);

        $this->assertSame($nullDashboardKey, $zeroDashboardKey);
        $this->assertSame($nullDashboardKey, $negativeDashboardKey);
    }

    private function mockUserWithRoles(
        bool $superAdmin = false,
        bool $systemManager = false,
        bool $financeManager = false,
        bool $branchManager = false,
        bool $stuff = false,
        bool $storeManager = false,
        ?int $branchId = null,
        ?int $employeeId = null,
    ): User {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isSuperAdmin')->andReturn($superAdmin);
        $user->shouldReceive('isSystemManager')->andReturn($systemManager);
        $user->shouldReceive('isFinanceManager')->andReturn($financeManager);
        $user->shouldReceive('isBranchManager')->andReturn($branchManager);
        $user->shouldReceive('isStuff')->andReturn($stuff);
        $user->shouldReceive('isStoreManager')->andReturn($storeManager);
        $user->shouldReceive('getAuthIdentifier')->andReturn(1);

        $user->setAttribute('branch_id', $branchId);
        $user->setRelation('employee', $employeeId !== null ? (object) ['id' => $employeeId] : null);

        return $user;
    }
}
