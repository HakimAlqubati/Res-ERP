@php
    $badges = [
        'ok'      => ['Working', 'success'],
        'running' => ['Running', 'info'],
        'waiting' => ['Waiting', 'gray'],
        'failed'  => ['Failed', 'danger'],
        'stuck'   => ['Stuck', 'danger'],
        'stopped' => ['Stopped', 'danger'],
        'missed'  => ['Missed', 'danger'],
        'locked'  => ['Blocked', 'warning'],
        'warning' => ['Check', 'warning'],
        'danger'  => ['Problem', 'danger'],
    ];

    $tasks = collect($scheduler['tasks']);
    $problems = $tasks->whereIn('status', ['failed', 'stuck', 'stopped', 'missed', 'locked'])->count();

    if (! $scheduler['scheduler_alive']) {
        $banner = ['bad', 'Scheduled tasks are not running on the server'];
    } elseif ($problems) {
        $banner = ['bad', $problems === 1 ? '1 task needs attention' : "{$problems} tasks need attention"];
    } else {
        $banner = ['ok', 'All tasks are running normally'];
    }
@endphp

<x-filament-panels::page>
    <style>
        .mon { display: flex; flex-direction: column; gap: 1.5rem; }
        .mon-banner { border-radius: .75rem; padding: .85rem 1rem; font-weight: 600; display: flex; gap: .6rem; align-items: center; }
        .mon-banner svg { width: 1.35rem; height: 1.35rem; }
        .mon-banner.ok { background: #ecfdf5; color: #065f46; }
        .mon-banner.bad { background: #fef2f2; color: #991b1b; }
        .dark .mon-banner.ok { background: rgba(16,185,129,.12); color: #6ee7b7; }
        .dark .mon-banner.bad { background: rgba(244,63,94,.12); color: #fda4af; }

        .mon-table { width: 100%; border-collapse: collapse; font-size: .875rem; }
        .mon-table th { text-align: start; font-weight: 500; font-size: .8rem; opacity: .6; padding: .5rem; }
        .mon-table td { padding: .75rem .5rem; border-top: 1px solid #f1f5f9; vertical-align: middle; }
        .dark .mon-table td { border-color: rgba(255,255,255,.06); }
        .mon-note { font-size: .78rem; opacity: .7; margin-top: .2rem; }

        .mon-grid { display: grid; gap: 1rem; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); }
        .mon-card { border: 1px solid #e5e7eb; border-radius: .75rem; padding: .9rem 1rem; }
        .dark .mon-card { border-color: rgba(255,255,255,.1); }
        .mon-card-top { display: flex; justify-content: space-between; align-items: center; font-size: .85rem; opacity: .8; }
        .mon-card-value { font-size: 1.25rem; font-weight: 700; margin-top: .35rem; }
    </style>

    <div class="mon" wire:poll.30s>
        <div class="mon-banner {{ $banner[0] }}">
            <x-filament::icon :icon="$banner[0] === 'ok' ? 'heroicon-o-check-circle' : 'heroicon-o-exclamation-triangle'" />
            {{ $banner[1] }}
        </div>

        <x-filament::section heading="Scheduled tasks">
            <table class="mon-table">
                <thead>
                    <tr>
                        <th>Task</th>
                        <th>Status</th>
                        <th>Last run</th>
                        <th>Next run</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($tasks as $task)
                        <tr>
                            <td>{{ $task['name'] }}</td>
                            <td>
                                <x-filament::badge :color="$badges[$task['status']][1]" style="width: fit-content">
                                    {{ $badges[$task['status']][0] }}
                                </x-filament::badge>
                                @if ($task['note'])
                                    <div class="mon-note">{{ $task['note'] }}</div>
                                @endif
                            </td>
                            <td>{{ $task['last_run']?->diffForHumans() ?? 'Not yet' }}</td>
                            <td>{{ $task['next_run']?->diffForHumans() ?? '' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-filament::section>

        <x-filament::section heading="System health">
            <div class="mon-grid">
                @foreach ($health as $check)
                    <div class="mon-card">
                        <div class="mon-card-top">
                            <span>{{ $check['label'] }}</span>
                            <x-filament::badge :color="$badges[$check['status']][1]">{{ $badges[$check['status']][0] }}</x-filament::badge>
                        </div>
                        <div class="mon-card-value">{{ $check['value'] }}</div>
                        <div class="mon-note">{{ $check['note'] }}</div>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
