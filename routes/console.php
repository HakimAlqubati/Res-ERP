<?php

use App\Console\Commands\SuspendOverdueTenantsCommand;
use App\Jobs\TestJob;
use App\Mail\GeneralNotificationMail;
use App\Models\CustomTenantModel;
use App\Models\NotificationSetting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/
 
// Schedule::call(function () {})->everyTwoMinutes();
Schedule::command('tenant:backup')
    ->dailyAt('04:00')
    ->timezone('Asia/Kuala_Lumpur');
// Schedule::command('test:cron')->everyMinute();
Schedule::command('notifications:warning')->everyFourHours();
Schedule::command('hr:overtime:auto-process')->everyThreeHours(23)->timezone('Asia/Kuala_Lumpur');
Schedule::command('hr:notify-pending-applications')->dailyAt('12:00')->timezone('Asia/Kuala_Lumpur');
Schedule::command('hr:auto-approve-terminations')->dailyAt('00:05')->timezone('Asia/Kuala_Lumpur');
Schedule::command(SuspendOverdueTenantsCommand::class)
    ->daily()
    ->timezone(config('app.schedule_timezone', config('app.timezone')))
    ->withoutOverlapping();

// Schedule::command('dashboards:warm-cache')
//     ->cron('0 */' . \App\Support\DashboardCache\DashboardCache::everyHours() . ' * * *')
//     ->withoutOverlapping(60);

// Task monitoring, keep this line last
\App\Services\Monitoring\ScheduledTaskMonitor::attach(app(\Illuminate\Console\Scheduling\Schedule::class));
