<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');


Schedule::command('app:auto-logout')
    ->everyThirtyMinutes();
Schedule::command('app:leave-balance-reset')->monthlyOn(1, '10:00');