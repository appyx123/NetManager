<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Schedule::command('billing:generate-monthly --notify')->dailyAt('00:00')->withoutOverlapping();
Schedule::command('billing:process-daily')->dailyAt('00:01')->withoutOverlapping();

