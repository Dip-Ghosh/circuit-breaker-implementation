<?php

use Illuminate\Support\Facades\Schedule;

// Run by the scheduler container: php artisan schedule:work
Schedule::command('notifications:retry-failed')->everyFiveMinutes()->withoutOverlapping();
