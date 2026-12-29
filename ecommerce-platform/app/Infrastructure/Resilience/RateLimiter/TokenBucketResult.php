<?php

namespace App\Infrastructure\Resilience\RateLimiter;

readonly class TokenBucketResult
{
    public function __construct(
        public bool $allowed,
        public int $limit,
        public int $remaining,
        public int $retryAfterSeconds,
        public int $resetAfterSeconds,
    ) {}

    /**
     * Standard rate limit response headers.
     *
     * @return array<string, string>
     */
    public function toHeaders(): array
    {
        $headers = [
            'X-RateLimit-Limit' => (string) $this->limit,
            'X-RateLimit-Remaining' => (string) $this->remaining,
            'X-RateLimit-Reset' => (string) $this->resetAfterSeconds,
        ];

        if (! $this->allowed) {
            $headers['Retry-After'] = (string) max(1, $this->retryAfterSeconds);
        }

        return $headers;
    }
}
