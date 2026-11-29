<?php

use App\Jobs\SendSubscriptionRenewalRemindersJob;
use App\Jobs\SyncRouterHealthJob;
use App\Jobs\SyncVoucherValidityJob;
use App\Models\ApiLog;
use App\Models\RouterHealthCheck;
use Illuminate\Support\Facades\Schedule;

Schedule::job(new SyncRouterHealthJob)
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::job(new SyncVoucherValidityJob)
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('model:prune', ['--model' => [ApiLog::class, RouterHealthCheck::class]])
    ->dailyAt('02:15')
    ->onOneServer();

Schedule::job(new SendSubscriptionRenewalRemindersJob)
    ->dailyAt(config('mmutech.subscription.reminder_time', '08:00'))
    ->withoutOverlapping()
    ->onOneServer();
