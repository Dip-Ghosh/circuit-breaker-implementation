<?php

namespace App\Jobs;

use App\Models\UrlClickEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RecordUrlClickJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        public readonly string $shortCode,
        public readonly string $referrer,
        public readonly string $ipHash,
        public readonly string $clickedAt,
    ) {}

    public function handle(): void
    {
        // In ultra-high scale deployments, emit to Kafka / ClickHouse here
        UrlClickEvent::create([
            'short_code' => $this->shortCode,
            'referrer' => mb_substr($this->referrer, 0, 255),
            'ip_hash' => $this->ipHash,
            'clicked_at' => $this->clickedAt,
        ]);
    }
}
