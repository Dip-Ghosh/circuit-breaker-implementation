<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('urls:prune-expired')->hourly();

// E-Commerce scheduled maintenance jobs
Schedule::command('ecommerce:reconcile-payments')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('ecommerce:prune-expired-tokens')->hourly()->withoutOverlapping();
Schedule::command('ecommerce:mark-abandoned-carts')->hourly()->withoutOverlapping();
