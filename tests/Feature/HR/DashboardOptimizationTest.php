<?php

declare(strict_types=1);

namespace Tests\Feature\HR;

use App\Console\Commands\HR\WarmDashboardCacheCommand;
use App\DTOs\HR\Dashboard\DashboardFilterDTO;
use App\Http\Controllers\Api\HR\DashboardController;
use App\Http\Middleware\LogUserActivity;
use App\Models\Branch;
use App\Models\CustomTenantModel;
use App\Models\User;
use App\Services\HR\Dashboard\DashboardCacheKeyBuilder;
use App\Services\HR\Dashboard\DashboardCacheService;
use App\Services\HR\Dashboard\DashboardService;
use App\Services\HR\Dashboard\DashboardWarmupService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Spatie\Multitenancy\Contracts\IsTenant;
use Tests\TestCase;

class DashboardOptimizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Auth::forgetGuards();
        app(IsTenant::class)::forgetCurrent();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Cache::flush();
        Auth::forgetGuards();
        app(IsTenant::class)::forgetCurrent();
        Mockery::close();

        parent::tearDown();
    }

    public function test_warmup_command_is_scheduled_every_thirty_minutes_without_overlapping(): void
    {
        $schedule = app(Schedule::class);

        $event = collect($schedule->events())->first(
            fn (Event $event): bool => str_contains((string) $event->command, 'hr:dashboard:warm-cache')
        );

        $this->assertNotNull($event, 'Expected hr:dashboard:warm-cache command to be scheduled.');
        $this->assertSame('*/30 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_dashboard_service_get_dashboard_data_delegates_and_preserves_structure(): void
    {
        $dto = new DashboardFilterDTO(branchId: 12, dateTime: Carbon::parse('2026-03-10 10:00:00'));

        $pending = ['absents_count' => 3, 'missing_checkouts_count' => 1];
        $maintenance = ['open' => 4, 'high_priority' => 2, 'in_progress' => 1];
        $attendance = [
            'today_attendance' => [['branch_id' => 12, 'present' => 8]],
            'last_7_days_attendance' => [['branch_id' => 12, 'history' => []]],
        ];

        $service = Mockery::mock(DashboardService::class)->makePartial();
        $service->shouldReceive('getPendingCounts')->once()->with($dto)->andReturn($pending);
        $service->shouldReceive('getAttendanceSummaries')->once()->with($dto)->andReturn($attendance);
        $service->shouldReceive('getMaintenanceAlerts')->once()->with($dto)->andReturn($maintenance);

        $result = $service->getDashboardData($dto);

        $this->assertSame([
            'pending_requests' => $pending,
            'maintenance_alerts' => $maintenance,
            'today_attendance' => $attendance['today_attendance'],
            'last_7_days_attendance' => $attendance['last_7_days_attendance'],
        ], $result);
    }

    public function test_dashboard_warmup_service_warms_global_and_active_branch_views(): void
    {
        Carbon::setTestNow(Carbon::parse('2030-05-15 08:00:00'));

        $branch = new Branch;
        $branch->id = 42;
        $branch->name = 'Warmup Branch';

        $dashboardService = Mockery::mock(DashboardService::class);
        $dashboardService->shouldReceive('getVisibleBranches')
            ->once()
            ->andReturn(collect([$branch]));
        $dashboardService->shouldReceive('getDashboardData')
            ->twice()
            ->andReturn(['warmed' => true]);

        $cacheService = app(DashboardCacheService::class);
        $warmupService = new DashboardWarmupService($dashboardService, $cacheService);

        $stats = $warmupService->warmCurrentTenant(includeBranches: true);

        $this->assertTrue($stats['global_warmed']);
        $this->assertSame(1, $stats['branches_warmed']);

        $keyBuilder = app(DashboardCacheKeyBuilder::class);
        $globalKey = $keyBuilder->forDashboard(new DashboardFilterDTO(null, null), DashboardCacheKeyBuilder::SCOPE_ALL);
        $branchKey = $keyBuilder->forDashboard(new DashboardFilterDTO(42, null), DashboardCacheKeyBuilder::SCOPE_ALL);

        $this->assertSame(['warmed' => true], Cache::get($globalKey));
        $this->assertSame(['warmed' => true], Cache::get($branchKey));
    }

    public function test_dashboard_controller_uses_cache_and_preserves_json_structure(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-10 10:00:00'));

        $expectedPayload = [
            'pending_requests' => ['absents_count' => 2, 'missing_checkouts_count' => 1],
            'maintenance_alerts' => ['open' => 3, 'high_priority' => 1, 'in_progress' => 2],
            'today_attendance' => [['branch_id' => 1, 'present' => 10]],
            'last_7_days_attendance' => [['branch_id' => 1, 'history' => []]],
        ];

        $dashboardService = Mockery::mock(DashboardService::class);
        $dashboardService->shouldReceive('getDashboardData')
            ->once()
            ->andReturn($expectedPayload);

        $controller = new DashboardController($dashboardService, app(DashboardCacheService::class));

        $response1 = $controller->index(Request::create('/api/hr/dashboard', 'GET'));
        $response2 = $controller->index(Request::create('/api/hr/dashboard', 'GET'));

        $this->assertSame(200, $response1->getStatusCode());
        $this->assertSame(['success' => true, 'data' => $expectedPayload], $response1->getData(true));
        $this->assertSame(['success' => true, 'data' => $expectedPayload], $response2->getData(true));
    }

    public function test_http_hr_dashboard_endpoint_miss_hit_warmup_and_role_isolation(): void
    {
        Carbon::setTestNow(Carbon::parse('2030-05-15 11:00:00'));

        $admin = new User;
        $admin->id = 1001;
        $admin->active = 1;
        $admin->setRelation('roles', collect([(object) ['id' => 1]]));
        $admin->setRelation('employee', null);

        $branchManager = new User;
        $branchManager->id = 1002;
        $branchManager->active = 1;
        $branchManager->branch_id = 77;
        $branchManager->setRelation('roles', collect([(object) ['id' => 7]]));
        $branchManager->setRelation('employee', null);

        $dashboardService = Mockery::mock(DashboardService::class);
        $dashboardService->shouldReceive('getDashboardData')
            ->twice()
            ->andReturn(
                ['scope' => 'admin'],
                ['scope' => 'branch_manager_77']
            );
        $this->app->instance(DashboardService::class, $dashboardService);

        // 1. Admin request: cache miss populates SCOPE_ALL cache; second request is a cache hit
        $this->withoutMiddleware(LogUserActivity::class)
            ->actingAs($admin, 'api')
            ->getJson('/api/hr/dashboard')
            ->assertOk()
            ->assertExactJson(['success' => true, 'data' => ['scope' => 'admin']]);

        $this->withoutMiddleware(LogUserActivity::class)
            ->actingAs($admin, 'api')
            ->getJson('/api/hr/dashboard')
            ->assertOk()
            ->assertExactJson(['success' => true, 'data' => ['scope' => 'admin']]);

        // 2. BranchManager MUST NOT receive Admin's cached payload — must compute and cache its own isolated key
        $this->withoutMiddleware(LogUserActivity::class)
            ->actingAs($branchManager, 'api')
            ->getJson('/api/hr/dashboard')
            ->assertOk()
            ->assertExactJson(['success' => true, 'data' => ['scope' => 'branch_manager_77']]);

        // 3. Explicit cache warmup for branch_id=88 serves HTTP GET immediately with zero service recomputation
        Cache::flush();
        $warmService = Mockery::mock(DashboardService::class);
        $warmService->shouldReceive('getVisibleBranches')->once()->andReturn(collect([(object) ['id' => 88, 'name' => 'Warmed Branch']]));
        $warmService->shouldReceive('getDashboardData')
            ->twice()
            ->andReturn(['scope' => 'warmed_global'], ['scope' => 'warmed_branch_88']);
        $this->app->instance(DashboardService::class, $warmService);

        app(DashboardWarmupService::class)->warmCurrentTenant(includeBranches: true);

        $this->withoutMiddleware(LogUserActivity::class)
            ->actingAs($admin, 'api')
            ->getJson('/api/hr/dashboard?branch_id=88')
            ->assertOk()
            ->assertExactJson(['success' => true, 'data' => ['scope' => 'warmed_branch_88']]);
    }

    public function test_warmup_command_warms_active_tenant_context_when_already_current(): void
    {
        $tenant = new CustomTenantModel;
        $tenant->id = 999;
        $tenant->name = 'Active HR Tenant';
        $tenant->database = 'ephemeral_hr_tenant_db';
        $tenant->active = true;
        $tenant->modules = [CustomTenantModel::MODULE_HR];

        app()->instance(config('multitenancy.current_tenant_container_key'), $tenant);

        $warmupService = Mockery::mock(DashboardWarmupService::class);
        $warmupService->shouldReceive('warmCurrentTenant')
            ->once()
            ->with(false)
            ->andReturn([
                'global_warmed' => true,
                'branches_warmed' => 0,
                'duration_ms' => 12,
            ]);
        $this->app->instance(DashboardWarmupService::class, $warmupService);

        $this->artisan(WarmDashboardCacheCommand::class, ['--global-only' => true])
            ->expectsOutputToContain('Active HR Tenant')
            ->assertSuccessful();
    }

    public function test_warmup_command_handles_exception_gracefully_when_tenant_is_already_current(): void
    {
        $tenant = new CustomTenantModel;
        $tenant->id = 998;
        $tenant->name = 'Failing HR Tenant';
        $tenant->database = 'ephemeral_failing_tenant_db';
        $tenant->active = true;
        $tenant->modules = [CustomTenantModel::MODULE_HR];

        app()->instance(config('multitenancy.current_tenant_container_key'), $tenant);

        $warmupService = Mockery::mock(DashboardWarmupService::class);
        $warmupService->shouldReceive('warmCurrentTenant')
            ->once()
            ->andThrow(new \RuntimeException('Simulated DB error'));
        $this->app->instance(DashboardWarmupService::class, $warmupService);

        $this->artisan(WarmDashboardCacheCommand::class, ['--global-only' => true])
            ->expectsOutputToContain('Failed warming tenant [Failing HR Tenant]')
            ->assertFailed();
    }

    public function test_warmup_command_filters_active_hr_tenants_and_skips_non_hr_using_isolated_memory_db(): void
    {
        $previousDefault = Config::get('database.default');
        $previousLandlord = Config::get('database.connections.landlord');
        $previousTenant = Config::get('database.connections.tenant');

        try {
            Config::set('database.connections.landlord', [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ]);
            DB::purge('landlord');
            $this->assertSame('sqlite', DB::connection('landlord')->getDriverName());

            Schema::connection('landlord')->create('tenants', function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->string('domain');
                $table->string('database')->nullable();
                $table->boolean('active')->default(true);
                $table->boolean('database_created')->default(true);
                $table->json('modules')->nullable();
                $table->softDeletes();
                $table->timestamps();
            });

            $hrTenant = CustomTenantModel::withoutEvents(fn (): CustomTenantModel => CustomTenantModel::create([
                'name' => 'Ephemeral HR Tenant',
                'domain' => 'ephemeral-hr.test',
                'database' => 'ephemeral_hr_only_db',
                'active' => true,
                'database_created' => true,
                'modules' => [CustomTenantModel::MODULE_HR],
            ]));

            $nonHrTenant = CustomTenantModel::withoutEvents(fn (): CustomTenantModel => CustomTenantModel::create([
                'name' => 'Ephemeral Stock Tenant',
                'domain' => 'ephemeral-stock.test',
                'database' => 'ephemeral_stock_only_db',
                'active' => true,
                'database_created' => true,
                'modules' => [CustomTenantModel::MODULE_STOCK],
            ]));

            CustomTenantModel::withoutEvents(fn (): CustomTenantModel => CustomTenantModel::create([
                'name' => 'Ephemeral Inactive HR Tenant',
                'domain' => 'ephemeral-inactive.test',
                'database' => 'ephemeral_inactive_hr_db',
                'active' => false,
                'database_created' => true,
                'modules' => [CustomTenantModel::MODULE_HR],
            ]));

            $warmupService = Mockery::mock(DashboardWarmupService::class);
            $warmupService->shouldReceive('warmCurrentTenant')
                ->once()
                ->with(false)
                ->andReturnUsing(function () use ($hrTenant): array {
                    $this->assertSame($hrTenant->database, app(IsTenant::class)::current()?->database);

                    return [
                        'global_warmed' => true,
                        'branches_warmed' => 0,
                        'duration_ms' => 5,
                    ];
                });
            $this->app->instance(DashboardWarmupService::class, $warmupService);

            // Targeting non-HR tenant explicitly must skip it
            $this->artisan(WarmDashboardCacheCommand::class, [
                '--tenant' => (string) $nonHrTenant->id,
                '--global-only' => true,
            ])
                ->expectsOutputToContain('No eligible active tenants found.')
                ->assertSuccessful();

            // Running without --tenant warms ONLY the active HR tenant and forgets tenant context afterwards
            $this->artisan(WarmDashboardCacheCommand::class, ['--global-only' => true])
                ->expectsOutputToContain('Ephemeral HR Tenant')
                ->assertSuccessful();

            $this->assertNull(app(IsTenant::class)::current());
        } finally {
            app(IsTenant::class)::forgetCurrent();
            DB::purge('landlord');
            DB::purge('tenant');
            Config::set('database.default', $previousDefault);
            Config::set('database.connections.landlord', $previousLandlord);
            Config::set('database.connections.tenant', $previousTenant);
            DB::setDefaultConnection((string) $previousDefault);
        }
    }
}
