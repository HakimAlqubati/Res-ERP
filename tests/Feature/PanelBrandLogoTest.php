<?php

namespace Tests\Feature;

use Spatie\Multitenancy\Contracts\IsTenant;
use Tests\TestCase;

class PanelBrandLogoTest extends TestCase
{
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

    public function test_public_logo_files_exist(): void
    {
        $this->assertFileExists(public_path('default.png'));
        $this->assertFileExists(public_path('default-wb.png'));
    }

    public function test_filament_panels_use_public_logos_instead_of_storage(): void
    {
        foreach (['admin', 'central', 'dev'] as $panelId) {
            $panel = filament()->getPanel($panelId);

            $favicon = (string) $panel->getFavicon();
            $brandLogo = (string) $panel->getBrandLogo();
            $darkModeBrandLogo = (string) $panel->getDarkModeBrandLogo();

            $this->assertStringEndsWith('/default.png', $favicon);
            $this->assertStringEndsWith('/default.png', $brandLogo);
            $this->assertStringEndsWith('/default-wb.png', $darkModeBrandLogo);

            $this->assertStringNotContainsString('/storage/logo/', $favicon);
            $this->assertStringNotContainsString('/storage/logo/', $brandLogo);
            $this->assertStringNotContainsString('/storage/logo/', $darkModeBrandLogo);
        }
    }

    public function test_panel_login_pages_render_public_brand_logos(): void
    {
        foreach (['/admin/login', '/central/login', '/dev/login'] as $path) {
            $response = $this->get('http://workbench.test' . $path)
                ->assertOk();

            $response->assertSee('/default.png', false);
            $response->assertSee('/default-wb.png', false);
            $response->assertDontSee('/storage/logo/', false);
        }
    }
}
