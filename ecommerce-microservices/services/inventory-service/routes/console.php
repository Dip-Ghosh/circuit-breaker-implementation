<?php

use Illuminate\Support\Facades\Schedule;

// Run by the scheduler container: `php artisan schedule:work`.
Schedule::command('inventory:release-expired')->everyMinute()->withoutOverlapping();
