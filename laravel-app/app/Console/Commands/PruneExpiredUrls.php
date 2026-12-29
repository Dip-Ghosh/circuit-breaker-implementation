<?php

namespace App\Console\Commands;

use App\Models\ShortUrl;
use Illuminate\Console\Command;

class PruneExpiredUrls extends Command
{
    protected $signature = 'urls:prune-expired';

    protected $description = 'Delete expired short URLs in safe chunks';

    public function handle(): int
    {
        $totalDeleted = 0;

        do {
            $deleted = ShortUrl::whereNotNull('expires_at')
                ->where('expires_at', '<=', now())
                ->limit(1000)
                ->delete();
            $totalDeleted += $deleted;
        } while ($deleted > 0);

        $this->info("Pruned {$totalDeleted} expired short URLs.");

        return self::SUCCESS;
    }
}
