<?php

return [

    'enabled' => env('DASHBOARD_CACHE_ENABLED', true),

    // Cache lifetime in hours.
    'ttl_hours' => (int) env('DASHBOARD_CACHE_TTL_HOURS', 24),

    // Each class must implement App\Support\DashboardCache\WarmableDashboard
    'dashboards' => [
        App\Services\HR\Dashboard\HrDashboard::class,
    ],

];
