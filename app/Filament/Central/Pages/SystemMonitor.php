<?php

namespace App\Filament\Central\Pages;

use App\Services\Monitoring\ScheduledTaskMonitor;
use App\Services\Monitoring\SystemHealthService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Artisan;

class SystemMonitor extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cpu-chip';

    protected static ?string $navigationLabel = 'System Monitor';

    protected static ?string $title = 'System Monitor';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.central.pages.system-monitor';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refresh')
                ->label('Refresh')
                ->icon('heroicon-o-arrow-path')
                ->action(fn () => null),

            Action::make('clearScheduleLocks')
                ->label('Unlock tasks')
                ->icon('heroicon-o-lock-open')
                ->color('warning')
                ->requiresConfirmation()
                ->modalDescription('Blocked tasks will run again on their next time.')
                ->action(function () {
                    Artisan::call('schedule:clear-cache');

                    Notification::make()->title('Tasks unlocked')->success()->send();
                }),
        ];
    }

    protected function getViewData(): array
    {
        return [
            'scheduler' => app(ScheduledTaskMonitor::class)->report(),
            'health' => app(SystemHealthService::class)->checks(),
        ];
    }
}
