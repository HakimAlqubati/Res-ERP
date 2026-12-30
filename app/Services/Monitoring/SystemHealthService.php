<?php

namespace App\Services\Monitoring;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Live health checks for the Central panel.
 * Each check returns: label, status (ok|warning|danger), value, note.
 */
class SystemHealthService
{
    public function checks(): array
    {
        return array_values(array_filter([
            $this->database(),
            $this->cache(),
            $this->redis(),
            $this->queue(),
            $this->failedJobs(),
            $this->disk(),
            $this->logErrors(),
            $this->settings(),
        ]));
    }

    private function database(): array
    {
        try {
            $ms = $this->measure(fn () => DB::select('select 1'));

            return $this->result('Database', $ms > 200 ? 'danger' : ($ms > 50 ? 'warning' : 'ok'), "{$ms} ms",
                $ms > 50 ? 'Responding slower than usual' : 'Fast');
        } catch (Throwable) {
            return $this->result('Database', 'danger', 'Down', 'Cannot connect');
        }
    }

    private function cache(): array
    {
        try {
            $key = 'monitor:' . Str::random(8);
            $ms = $this->measure(function () use ($key) {
                Cache::put($key, 'ok', 10);
                throw_unless(Cache::get($key) === 'ok', new \RuntimeException());
                Cache::forget($key);
            });

            return $this->result('Cache', $ms > 100 ? 'warning' : 'ok', "{$ms} ms",
                config('cache.default') === 'file' ? 'Working, Redis would be faster' : 'Working');
        } catch (Throwable) {
            return $this->result('Cache', 'danger', 'Down', 'Cannot read or write');
        }
    }

    private function redis(): ?array
    {
        $used = in_array('redis', [config('cache.default'), config('queue.default'), config('session.driver')], true);
        if (! $used) {
            return null;
        }

        try {
            $ms = $this->measure(fn () => Redis::connection()->ping());

            return $this->result('Redis', 'ok', "{$ms} ms", 'Working');
        } catch (Throwable) {
            return $this->result('Redis', 'danger', 'Down', 'Cannot connect');
        }
    }

    private function queue(): array
    {
        if (config('queue.default') === 'sync') {
            return $this->result('Queue', 'warning', 'No worker', 'Jobs run during page load');
        }

        try {
            $size = Queue::size();

            return $this->result('Queue', $size > 500 ? 'danger' : ($size > 100 ? 'warning' : 'ok'), "{$size} waiting",
                $size > 100 ? 'Jobs are piling up' : 'Normal');
        } catch (Throwable) {
            return $this->result('Queue', 'danger', 'Down', 'Cannot reach the queue');
        }
    }

    private function failedJobs(): ?array
    {
        $table = config('queue.failed.table', 'failed_jobs');

        try {
            if (! Schema::hasTable($table)) {
                return null;
            }

            $today = DB::table($table)->where('failed_at', '>=', now()->subDay())->count();
            $latest = $today ? DB::table($table)->latest('failed_at')->value('payload') : null;
            $name = $latest ? class_basename(json_decode($latest, true)['displayName'] ?? '') : null;

            return $this->result('Failed jobs', $today ? 'danger' : 'ok', (string) $today,
                $name ? "Last one: {$name}" : 'None in the last 24 hours');
        } catch (Throwable) {
            return null;
        }
    }

    private function disk(): ?array
    {
        $free = @disk_free_space(storage_path());
        $total = @disk_total_space(storage_path());
        if (! $free || ! $total) {
            return null;
        }

        $pct = round($free / $total * 100);

        return $this->result('Disk space', $pct < 10 ? 'danger' : ($pct < 20 ? 'warning' : 'ok'), "{$pct}% free",
            $this->bytes($free) . ' left');
    }

    private function logErrors(): array
    {
        $file = storage_path('logs/laravel.log');
        $count = 0;

        if (is_file($file)) {
            $handle = fopen($file, 'r');
            fseek($handle, max(0, filesize($file) - 2 * 1024 * 1024));
            $tail = (string) stream_get_contents($handle);
            fclose($handle);

            $count = preg_match_all('/^\[' . now()->format('Y-m-d') . '[^\]]*\] \w+\.(ERROR|CRITICAL|ALERT|EMERGENCY):/m', $tail);
        }

        return $this->result('Errors today', $count > 50 ? 'danger' : ($count ? 'warning' : 'ok'), (string) $count,
            $count ? 'Check the log file' : 'No errors');
    }

    private function settings(): array
    {
        $issues = collect([
            config('app.debug') ? 'debug mode on' : null,
            ! app()->configurationIsCached() ? 'config not cached' : null,
            ! app()->routesAreCached() ? 'routes not cached' : null,
        ])->filter();

        return $this->result('Speed settings', $issues->isEmpty() ? 'ok' : 'warning',
            $issues->isEmpty() ? 'Optimized' : 'Needs tuning',
            $issues->isEmpty() ? 'All good' : Str::ucfirst($issues->implode(', ')));
    }

    /* Helpers */

    private function result(string $label, string $status, string $value, string $note): array
    {
        return compact('label', 'status', 'value', 'note');
    }

    private function measure(callable $callback): float
    {
        $start = microtime(true);
        $callback();

        return round((microtime(true) - $start) * 1000);
    }

    private function bytes(float|int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }

        return round($bytes, 1) . ' ' . $units[$i];
    }
}
