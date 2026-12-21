<?php

namespace App\Support\DashboardCache;

interface WarmableDashboard
{
    /** Short unique name, used in the cache key. */
    public function name(): string;

    /** Tenant module required for this dashboard, or null for all tenants. */
    public function module(): ?string;

    /** Build the dashboard data for the given filters. */
    public function build(array $params): array;

    /** Filter sets to prepare ahead of time by the cron job. */
    public function warmParams(): array;
}
