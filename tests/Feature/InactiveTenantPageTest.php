<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\TenantInactiveException;
use App\Models\CustomTenantModel;
use App\Models\User;
use App\TenantFinders\CustomTenantFinder;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Spatie\Multitenancy\Contracts\IsTenant;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class InactiveTenantPageTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['landlord'];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'multitenancy.central_domain' => 'workbench.test',
            'multitenancy.central_domains' => ['workbench.test', 'localhost', '127.0.0.1'],
            'multitenancy.dev_bypass_secret' => null,
        ]);

        app(IsTenant::class)::forgetCurrent();
    }

    protected function tearDown(): void
    {
        app(IsTenant::class)::forgetCurrent();

        parent::tearDown();
    }

    protected function createTenantWithoutObserver(bool $active): CustomTenantModel
    {
        $suffix = strtolower(Str::random(10));

        return CustomTenantModel::withoutEvents(fn (): CustomTenantModel => CustomTenantModel::create([
            'name' => "Tenant {$suffix}",
            'domain' => "tenant-{$suffix}.workbench.test",
            'database' => "tenant_test_{$suffix}",
            'active' => $active,
            'daily_backup_enabled' => false,
            'database_created' => false,
            'modules' => [],
        ]));
    }

    public function test_inactive_tenant_renders_service_interrupted_page_without_403_framing(): void
    {
        $tenant = $this->createTenantWithoutObserver(active: false);
        $finder = new CustomTenantFinder();
        $request = Request::create("http://{$tenant->domain}/admin");

        $caught = null;

        try {
            $finder->findForRequest($request);
            $this->fail('Expected TenantInactiveException for inactive tenant.');
        } catch (TenantInactiveException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(HttpException::class, $caught);
        $this->assertSame(503, $caught->getStatusCode());

        $response = app(ExceptionHandler::class)->render($request, $caught);

        $this->assertSame(503, $response->getStatusCode());

        $html = (string) $response->getContent();

        $this->assertStringContainsString('<html lang="en" dir="ltr">', $html);
        $this->assertStringContainsString('Service Temporarily Interrupted', $html);
        $this->assertStringContainsString(
            'Access has been paused. This may be due to an overdue invoice or a related account issue. Please contact system administration to restore service.',
            $html
        );
        $this->assertStringContainsString('Refresh Page', $html);
        $this->assertStringContainsString('window.location.reload()', $html);

        $this->assertStringNotContainsString('403', $html);
        $this->assertStringNotContainsString('Access Denied', $html);
        $this->assertStringNotContainsString('ACCESS DENIED', $html);
        $this->assertStringNotContainsString('This tenant is inactive.', $html);
        $this->assertStringNotContainsString('Return to Dashboard', $html);
        $this->assertStringNotContainsString('Lock Icon', $html);
    }

    public function test_inactive_tenant_returns_json_503_when_request_expects_json(): void
    {
        $tenant = $this->createTenantWithoutObserver(active: false);
        $finder = new CustomTenantFinder();
        $request = Request::create(
            "http://{$tenant->domain}/api/v1/health",
            'GET',
            [],
            [],
            [],
            ['HTTP_ACCEPT' => 'application/json']
        );

        try {
            $finder->findForRequest($request);
            $this->fail('Expected TenantInactiveException for inactive tenant JSON request.');
        } catch (TenantInactiveException $exception) {
            $response = app(ExceptionHandler::class)->render($request, $exception);

            $this->assertSame(503, $response->getStatusCode());
            $this->assertJsonStringEqualsJsonString(
                json_encode([
                    'message' => 'Access has been paused. This may be due to an overdue invoice or a related account issue. Please contact system administration to restore service.',
                ], JSON_THROW_ON_ERROR),
                (string) $response->getContent()
            );
        }
    }

    public function test_inactive_tenant_allows_valid_dev_bypass_and_rejects_invalid_bypass(): void
    {
        config(['multitenancy.dev_bypass_secret' => 'top-secret-token']);

        $tenant = $this->createTenantWithoutObserver(active: false);
        $finder = new CustomTenantFinder();

        $invalidRequest = Request::create("http://{$tenant->domain}/admin?dev=wrong-token");
        $this->expectException(TenantInactiveException::class);
        $finder->findForRequest($invalidRequest);
    }

    public function test_inactive_tenant_returns_tenant_model_with_valid_dev_bypass(): void
    {
        config(['multitenancy.dev_bypass_secret' => 'top-secret-token']);

        $tenant = $this->createTenantWithoutObserver(active: false);
        $finder = new CustomTenantFinder();

        $validQueryRequest = Request::create("http://{$tenant->domain}/admin?dev=top-secret-token");
        $resolvedFromQuery = $finder->findForRequest($validQueryRequest);
        $this->assertNotNull($resolvedFromQuery);
        $this->assertSame($tenant->id, $resolvedFromQuery->id);

        $validCookieRequest = Request::create(
            "http://{$tenant->domain}/admin",
            'GET',
            [],
            ['dev_bypass' => 'top-secret-token']
        );
        $resolvedFromCookie = $finder->findForRequest($validCookieRequest);
        $this->assertNotNull($resolvedFromCookie);
        $this->assertSame($tenant->id, $resolvedFromCookie->id);
    }

    public function test_active_tenant_resolves_and_unknown_tenant_still_aborts_503_without_inactive_page(): void
    {
        $activeTenant = $this->createTenantWithoutObserver(active: true);
        $finder = new CustomTenantFinder();

        $resolved = $finder->findForRequest(Request::create("http://{$activeTenant->domain}/admin"));
        $this->assertNotNull($resolved);
        $this->assertSame($activeTenant->id, $resolved->id);

        $unknownRequest = Request::create('http://missing-tenant.workbench.test/admin');

        try {
            $finder->findForRequest($unknownRequest);
            $this->fail('Expected HttpException(503) for unknown tenant.');
        } catch (HttpException $exception) {
            $this->assertNotInstanceOf(TenantInactiveException::class, $exception);
            $this->assertSame(503, $exception->getStatusCode());
            $this->assertSame('This tenant is not found.', $exception->getMessage());

            $response = app(ExceptionHandler::class)->render($unknownRequest, $exception);
            $this->assertSame(503, $response->getStatusCode());
            $this->assertStringNotContainsString('overdue invoice', (string) $response->getContent());
        }
    }

    public function test_standard_403_access_denied_page_remains_intact(): void
    {
        $user = new User();
        $user->id = 999999;
        $user->name = 'Staff User';
        $user->email = 'staff@example.com';
        $user->active = 1;

        $role = new Role();
        $role->id = 8;
        $role->name = 'staff';

        $user->setRelation('roles', new Collection([$role]));
        $user->setRelation('employee', null);

        $response = $this->actingAs($user, 'web')
            ->get('http://workbench.test/central');

        $response->assertForbidden();
        $response->assertSee('403', false);
        $response->assertSee('Access Denied', false);
        $response->assertSee('Return to Dashboard', false);
        $response->assertDontSee('Service Temporarily Interrupted', false);
        $response->assertDontSee('Refresh Page', false);

        // Also verify custom 403 message rendering (e.g. CheckUserActive) remains intact
        $custom403 = new HttpException(403, 'Your account is inactive. Please contact the administrator.');
        $rendered = app(ExceptionHandler::class)->render(Request::create('http://workbench.test/admin'), $custom403);

        $this->assertSame(403, $rendered->getStatusCode());
        $html = (string) $rendered->getContent();
        $this->assertStringContainsString('403', $html);
        $this->assertStringContainsString('Access Denied', $html);
        $this->assertStringContainsString('Your account is inactive. Please contact the administrator.', $html);
        $this->assertStringContainsString('Return to Dashboard', $html);
        $this->assertStringNotContainsString('Service Temporarily Interrupted', $html);
    }

    public function test_boot_time_non_console_http_kernel_renders_inactive_tenant_page(): void
    {
        $tenant = $this->createTenantWithoutObserver(active: false);

        // Verify a fresh non-console application booting MultitenancyServiceProvider
        // catches TenantInactiveException and renders the HTML page cleanly.
        $previousApp = $this->app;
        $landlordPdo = $this->getConnection('landlord')->getPdo();

        try {
            $freshApp = require base_path('bootstrap/app.php');
            $freshApp->detectEnvironment(fn (): string => 'testing');
            $reflection = new \ReflectionProperty($freshApp, 'isRunningInConsole');
            $reflection->setAccessible(true);
            $reflection->setValue($freshApp, false);

            $freshApp->resolving('db', function ($db) use ($landlordPdo): void {
                $db->connection('landlord')->setPdo($landlordPdo);
            });

            $kernel = $freshApp->make(HttpKernel::class);
            $response = $kernel->handle(Request::create("http://{$tenant->domain}/admin"));

            $this->assertSame(503, $response->getStatusCode());
            $html = (string) $response->getContent();
            $this->assertStringContainsString('Service Temporarily Interrupted', $html);
            $this->assertStringContainsString(
                'Access has been paused. This may be due to an overdue invoice or a related account issue. Please contact system administration to restore service.',
                $html
            );
            $this->assertStringContainsString('Refresh Page', $html);
            $this->assertStringNotContainsString('403', $html);
        } finally {
            \Illuminate\Container\Container::setInstance($previousApp);
            \Illuminate\Support\Facades\Facade::clearResolvedInstances();
            \Illuminate\Support\Facades\Facade::setFacadeApplication($previousApp);
        }
    }
}
