<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('erp:sync-products')
    ->dailyAt(config('services.erp.sync_time', '03:00'))
    ->withoutOverlapping();

// Hourly, so images from the nightly sync and from the admin sync button both get their local copy.
Schedule::command('erp:sync-images')
    ->hourlyAt(30)
    ->withoutOverlapping();
