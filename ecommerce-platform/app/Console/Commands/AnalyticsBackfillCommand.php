<?php

namespace App\Console\Commands;

use App\Application\Analytics\AnalyticsBackfillService;
use Illuminate\Console\Command;

class AnalyticsBackfillCommand extends Command
{
    protected $signature = 'ecommerce:analytics-backfill {--days= : Only orders and carts from the last N days}';

    protected $description = 'Load warehouses, confirmed orders and the cart funnel from core_db into analytics_dw. Safe to run again.';

    public function handle(AnalyticsBackfillService $backfill): int
    {
        $days = $this->option('days');
        $since = $days !== null ? now()->subDays(max(1, (int) $days)) : null;

        $result = $backfill->run($since);

        $this->info("Loaded {$result['warehouses']} warehouse(s), {$result['orders']} order(s) and {$result['carts']} cart(s) into analytics_dw.");

        return self::SUCCESS;
    }
}
