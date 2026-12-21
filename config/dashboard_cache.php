<?php

return [

    'enabled' => env('DASHBOARD_CACHE_ENABLED', true),

    // How often the cron job rebuilds dashboards (1 to 23).
    'every_hours' => (int) env('DASHBOARD_CACHE_EVERY_HOURS', 2),

    // Each class must implement App\Support\DashboardCache\WarmableDashboard
    'dashboards' => [
        App\Services\HR\Dashboard\HrDashboard::class,
    ],

];
