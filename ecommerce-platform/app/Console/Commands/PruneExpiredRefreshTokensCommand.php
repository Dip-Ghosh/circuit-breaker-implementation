<?php

namespace App\Console\Commands;

use App\Models\IdempotencyKey;
use App\Models\RefreshToken;
use Illuminate\Console\Command;

class PruneExpiredRefreshTokensCommand extends Command
{
    protected $signature = 'ecommerce:prune-expired-tokens';

    protected $description = 'Prune expired/revoked refresh tokens and expired checkout idempotency keys.';

    public function handle(): int
    {
        $deletedTokens = RefreshToken::query()
            ->where('expires_at', '<', now())
            ->orWhere(function ($q) {
                $q->whereNotNull('revoked_at')->where('revoked_at', '<', now()->subDays(7));
            })
            ->delete();

        $deletedKeys = IdempotencyKey::query()
            ->where('expires_at', '<', now())
            ->delete();

        $this->info("Pruned {$deletedTokens} refresh token(s) and {$deletedKeys} idempotency key(s).");

        return self::SUCCESS;
    }
}
