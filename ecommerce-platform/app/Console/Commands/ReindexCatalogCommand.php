<?php

namespace App\Console\Commands;

use App\Infrastructure\Search\ElasticsearchSyncService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Rebuilds the Elasticsearch product index (keywords and embedding vectors)
 * from MongoDB. Run it after the first deploy, after a bulk catalogue import,
 * or after restoring a backup. Until it has run, search falls back to MongoDB
 * (still correct, slower).
 */
class ReindexCatalogCommand extends Command
{
    protected $signature = 'ecommerce:reindex-catalog';

    protected $description = 'Rebuild the Elasticsearch product index from MongoDB (catalog_db).';

    public function handle(ElasticsearchSyncService $sync): int
    {
        try {
            $count = $sync->reindexAll();
        } catch (Throwable $e) {
            $this->error('Re-index failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Indexed {$count} products.");

        return self::SUCCESS;
    }
}
