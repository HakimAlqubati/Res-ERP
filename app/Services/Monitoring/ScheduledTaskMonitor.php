<?php

namespace App\Services\Monitoring;

use Carbon\Carbon;
use Cron\CronExpression;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tracks scheduled task runs in a JSON file (no database tables).
 * A file is used instead of cache because tenant switching changes the cache prefix.
 */
class ScheduledTaskMonitor
{
    public const HEARTBEAT_NAME = 'monitor:scheduler-heartbeat';

    private const MISSED_GRACE_MINUTES = 10;
    private const STUCK_AFTER_MINUTES = 120;

    private const NAMES = [
        'tenant:backup' => 'Daily backup',
        'notifications:warning' => 'Warning notifications',
        'hr:overtime:auto-process' => 'Overtime processing',
        'hr:notify-pending-applications' => 'Pending requests reminder',
        'hr:auto-approve-terminations' => 'Terminations auto approval',
        'tenants:suspend-overdue' => 'Suspend overdue tenants',
        'dashboards:warm-cache' => 'Dashboard cache refresh',
    ];

    public static function path(): string
    {
        return storage_path('app/monitoring/scheduled-tasks.json');
    }

    /** Call at the end of routes/console.php */
    public static function attach(Schedule $schedule): void
    {
        $schedule->call(fn () => app(self::class)->heartbeat())
            ->everyMinute()
            ->name(self::HEARTBEAT_NAME);

        foreach ($schedule->events() as $event) {
            if (self::keyFor($event) === self::HEARTBEAT_NAME) {
                continue;
            }

            $event
                ->before(fn () => app(self::class)->markStarted($event))
                ->onSuccess(fn () => app(self::class)->markSucceeded($event))
                ->onFailureWithOutput(fn ($output = null) => app(self::class)->markFailed($event, (string) $output));
        }
    }

    public static function keyFor(Event $event): string
    {
        if ($event instanceof CallbackEvent) {
            return $event->description ?: 'closure:' . sha1($event->getSummaryForDisplay());
        }

        $command = (string) $event->command;
        if (Str::contains($command, 'artisan')) {
            $command = trim(Str::after($command, 'artisan'), " '\"");
        }

        return $command ?: sha1($event->mutexName());
    }

    public static function nameFor(string $key): string
    {
        return self::NAMES[$key] ?? Str::headline(str_replace(':', ' ', $key));
    }

    /* Writers */

    public function heartbeat(): void
    {
        $this->update(function (array $state) {
            $state['heartbeat_at'] = now()->toIso8601String();
            $state['installed_at'] ??= now()->toIso8601String();

            return $state;
        });
    }

    public function markStarted(Event $event): void
    {
        $this->updateTask($event, function (array $task) {
            $task['last_started_at'] = now()->toIso8601String();
            $task['status'] = 'running';

            return $task;
        });
    }

    public function markSucceeded(Event $event): void
    {
        $this->updateTask($event, function (array $task) {
            $task['last_finished_at'] = now()->toIso8601String();
            $task['last_success_at'] = $task['last_finished_at'];
            $task['status'] = 'success';
            $task['last_error'] = null;

            return $task;
        });
    }

    public function markFailed(Event $event, string $output = ''): void
    {
        $this->updateTask($event, function (array $task) use ($output) {
            $task['last_finished_at'] = now()->toIso8601String();
            $task['status'] = 'failed';
            $task['last_error'] = $this->firstLine($output);

            return $task;
        });
    }

    /* Reader */

    public function report(): array
    {
        $state = $this->read();
        $heartbeatAt = $this->date($state['heartbeat_at'] ?? null);
        $schedulerAlive = $heartbeatAt && $heartbeatAt->diffInMinutes(now()) <= 3;

        $rows = [];

        foreach ($this->scheduledEvents() as $event) {
            $key = self::keyFor($event);
            if ($key === self::HEARTBEAT_NAME) {
                continue;
            }

            $task = $state['tasks'][$key] ?? [];
            [$status, $note] = $this->diagnose($event, $task, $schedulerAlive, $state['installed_at'] ?? null);

            $rows[] = [
                'name' => self::nameFor($key),
                'status' => $status,
                'note' => $note,
                'last_run' => $this->date($task['last_started_at'] ?? null),
                'next_run' => $this->safe(fn () => Carbon::instance($event->nextRunDate())),
            ];
        }

        return [
            'scheduler_alive' => $schedulerAlive,
            'heartbeat_at' => $heartbeatAt,
            'tasks' => $rows,
        ];
    }

    /** @return array{0: string, 1: ?string} */
    private function diagnose(Event $event, array $task, bool $schedulerAlive, ?string $installedAt): array
    {
        $startedAt = $this->date($task['last_started_at'] ?? null);

        if (! $schedulerAlive) {
            return ['stopped', 'Scheduler is not running'];
        }

        if (($task['status'] ?? null) === 'running' && $startedAt) {
            return $startedAt->diffInMinutes(now()) > self::STUCK_AFTER_MINUTES
                ? ['stuck', 'Started ' . $startedAt->diffForHumans() . ' and never finished']
                : ['running', null];
        }

        if ($event->withoutOverlapping && $this->safe(fn () => $event->mutex->exists($event))) {
            return ['locked', 'Blocked by an old lock, use Unlock tasks'];
        }

        if (($task['status'] ?? null) === 'failed') {
            return ['failed', $task['last_error'] ?? 'Last run failed'];
        }

        $previousDue = $this->previousDue($event);
        $since = $this->date($installedAt);

        if ($previousDue && $since && $previousDue->gt($since)) {
            $ranOnTime = $startedAt && $startedAt->gte($previousDue->copy()->subMinute());

            if (! $ranOnTime && now()->gt($previousDue->copy()->addMinutes(self::MISSED_GRACE_MINUTES))) {
                return ['missed', 'Did not run at ' . $previousDue->format('H:i')];
            }
        }

        return $startedAt ? ['ok', null] : ['waiting', null];
    }

    /* Helpers */

    /** console.php is not loaded in web requests, so load it when needed. */
    private function scheduledEvents(): array
    {
        $events = app(Schedule::class)->events();

        if (empty($events)) {
            app(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $events = app(Schedule::class)->events();
        }

        return $events;
    }

    private function previousDue(Event $event): ?Carbon
    {
        return $this->safe(function () use ($event) {
            $tz = $event->timezone ?: config('app.timezone');

            return Carbon::instance(
                (new CronExpression($event->expression))->getPreviousRunDate(now($tz), 0, true)
            )->setTimezone(config('app.timezone'));
        });
    }

    private function firstLine(string $output): string
    {
        $line = collect(preg_split('/\R/', trim($output)))
            ->map(fn ($l) => trim($l))
            ->first(fn ($l) => $l !== '');

        return $line ? Str::limit($line, 120) : 'Last run failed';
    }

    private function date(?string $value): ?Carbon
    {
        return $value ? Carbon::parse($value)->setTimezone(config('app.timezone')) : null;
    }

    private function safe(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (Throwable) {
            return null;
        }
    }

    private function updateTask(Event $event, callable $mutator): void
    {
        $key = self::keyFor($event);

        $this->update(function (array $state) use ($key, $mutator) {
            $state['installed_at'] ??= now()->toIso8601String();
            $state['tasks'][$key] = $mutator($state['tasks'][$key] ?? []);

            return $state;
        });
    }

    public function read(): array
    {
        $path = self::path();
        if (! is_file($path)) {
            return [];
        }

        $data = json_decode((string) @file_get_contents($path), true);

        return is_array($data) ? $data : [];
    }

    /** Locked read and write, tasks can finish at the same time. */
    private function update(callable $mutator): void
    {
        try {
            $path = self::path();
            if (! is_dir(dirname($path))) {
                @mkdir(dirname($path), 0775, true);
            }

            $handle = fopen($path, 'c+');
            if (! $handle) {
                return;
            }

            try {
                flock($handle, LOCK_EX);
                $current = json_decode((string) stream_get_contents($handle), true);
                $next = $mutator(is_array($current) ? $current : []);

                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, json_encode($next, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                fflush($handle);
            } finally {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        } catch (Throwable $e) {
            // Never break the real task because of monitoring.
            report($e);
        }
    }
}
