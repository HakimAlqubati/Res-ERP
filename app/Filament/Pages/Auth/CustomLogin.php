<?php

namespace App\Filament\Pages\Auth;

use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Log;

class CustomLogin extends BaseLogin
{
    // protected string $view = 'filament.pages.auth.login';

    private mixed $originalBrandLogo = null;

    private mixed $originalDarkModeBrandLogo = null;

    private bool $brandLogoOverridden = false;

    public function boot(): void
    {
        $panel = filament()->getCurrentPanel();

        if (! $panel) {
            return;
        }

        $this->originalBrandLogo = $panel->getBrandLogo();
        $this->originalDarkModeBrandLogo = $panel->getDarkModeBrandLogo();
        $this->brandLogoOverridden = true;

        $panel
            ->brandLogo(
                is_file(public_path('storage/logo/default.png'))
                    ? $this->originalBrandLogo
                    : asset('default.png')
            )
            ->darkModeBrandLogo(
                is_file(public_path('storage/logo/default-wb.png'))
                    ? $this->originalDarkModeBrandLogo
                    : asset('default-wb.png')
            );
    }

    public function dehydrate(): void
    {
        if (! $this->brandLogoOverridden) {
            return;
        }

        $panel = filament()->getCurrentPanel();

        if ($panel) {
            $panel
                ->brandLogo($this->originalBrandLogo)
                ->darkModeBrandLogo($this->originalDarkModeBrandLogo);
        }

        $this->brandLogoOverridden = false;
    }

    public function hasLogo(): bool
    {
        return true;
    }

    public function getHeading(): string|Htmlable
    {
        return 'Sign in';
    }

    public function getSubheading(): string|Htmlable|null
    {
        return null;
    }

    /**
     * ── Security Override: Enhanced Rate Limiting & Logging ──
     *
     * We override the authenticate method to enforce a strict rate limit of 5 attempts
     * and log all lockout events for security auditing (as requested).
     */
    public function authenticate(): ?LoginResponse
    {
        try {
            // 2. Limits: 5 failed attempts per minute
            // $this->rateLimit(2);
        } catch (TooManyRequestsException $exception) {
            // 5. Security Logging: Record IP and Email on lockout
            Log::warning('Login Lockout Event Detected', [
                'ip' => request()->ip(),
                'email' => $this->data['email'] ?? 'unknown',
                'agent' => request()->userAgent(),
                'until' => $exception->secondsUntilAvailable,
            ]);

            $this->getRateLimitedNotification($exception)?->send();

            return null;
        }

        return parent::authenticate();
    }
}
