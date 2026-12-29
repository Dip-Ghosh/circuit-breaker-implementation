<?php

use Illuminate\Support\Facades\Schedule;

/*
| Scheduled maintenance. In production run ONE scheduler container
| (`php artisan schedule:work`); onOneServer() guards against accidental
| duplicates when a cache lock store such as Redis is shared.
*/

Schedule::command('ecommerce:reconcile-payments')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('ecommerce:prune-expired-tokens')->hourly()->withoutOverlapping()->onOneServer();
Schedule::command('ecommerce:mark-abandoned-carts')->hourly()->withoutOverlapping()->onOneServer();
Schedule::command('queue:prune-failed --hours=168')->daily()->onOneServer();
Schedule::command('auth:clear-resets')->everyFifteenMinutes()->onOneServer();
