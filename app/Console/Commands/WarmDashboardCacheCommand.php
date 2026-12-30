<?php

namespace App\Console\Commands;

use App\Models\CustomTenantModel;
use App\Support\DashboardCache\DashboardCache;
use App\Support\DashboardCache\WarmableDashboard;
use Illuminate\Console\Command;
use Throwable;

class WarmDashboardCacheCommand extends Command
{
    protected $signature = 'dashboards:warm-cache {--tenant= : Run for one tenant only}';

    protected $description = 'Prepare dashboard data ahead of time so users get it instantly';

    public function handle(): int
    {
        $tenants = CustomTenantModel::where('active', true)
            ->when($this->option('tenant'), fn ($q, $id) => $q->whereKey($id))
            ->get();

        if ($tenants->isEmpty()) {
            $this->warn('No active tenants found.');

            return self::SUCCESS;
        }

        $failed = 0;

        foreach ($tenants as $tenant) {
            try {
                $tenant->makeCurrent();
                $failed += $this->warmAll($tenant);
            } catch (Throwable $e) {
                $failed++;
                $this->error("{$tenant->name}: {$e->getMessage()}");
                report($e);
            } finally {
                CustomTenantModel::forgetCurrent();
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return int number of failed dashboards */
    private function warmAll(?CustomTenantModel $tenant): int
    {
        $failed = 0;

        foreach (DashboardCache::dashboards() as $dashboard) {
            if ($tenant && $dashboard->module() && ! $tenant->hasModule($dashboard->module())) {
                continue;
            }

            $failed += $this->warm($dashboard, $tenant?->name ?? 'default');
        }

        return $failed;
    }

    private function warm(WarmableDashboard $dashboard, string $label): int
    {
        $start = microtime(true);

        try {
            $sets = $dashboard->warmParams();

            foreach ($sets as $params) {
                DashboardCache::refresh($dashboard, $params);
            }

            $seconds = round(microtime(true) - $start, 1);
            $this->info("{$label} / {$dashboard->name()}: " . count($sets) . " views in {$seconds}s");

            return 0;
        } catch (Throwable $e) {
            $this->error("{$label} / {$dashboard->name()}: {$e->getMessage()}");
            report($e);

            return 1;
        }
    }
}
