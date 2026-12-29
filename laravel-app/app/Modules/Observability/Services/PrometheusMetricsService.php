<?php

namespace App\Modules\Observability\Services;

use App\Modules\Order\Models\Order;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Lightweight, zero-extension Prometheus metrics collector supporting Redis (production)
 * and Cache fallback (local tests). Exports Prometheus text exposition format 0.0.4.
 */
class PrometheusMetricsService
{
    private const PREFIX = 'prom:metrics:';

    /** @var array<int, float> */
    private const LATENCY_BUCKETS = [0.01, 0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0];

    public function recordHttpRequest(string $method, string $route, int $status, float $durationSeconds): void
    {
        $labels = json_encode(['method' => strtoupper($method), 'route' => $route, 'status' => (string) $status]);
        $this->incrementHash('http_requests_total', (string) $labels);

        $durLabels = json_encode(['method' => strtoupper($method), 'route' => $route]);
        $this->incrementFloatHash('http_request_duration_seconds_sum', (string) $durLabels, $durationSeconds);
        $this->incrementHash('http_request_duration_seconds_count', (string) $durLabels);

        foreach (self::LATENCY_BUCKETS as $le) {
            if ($durationSeconds <= $le) {
                $bLabels = json_encode(['method' => strtoupper($method), 'route' => $route, 'le' => (string) $le]);
                $this->incrementHash('http_request_duration_seconds_bucket', (string) $bLabels);
            }
        }
        $infLabels = json_encode(['method' => strtoupper($method), 'route' => $route, 'le' => '+Inf']);
        $this->incrementHash('http_request_duration_seconds_bucket', (string) $infLabels);
    }

    public function incrementOrderPlaced(string $paymentMethod = 'unknown'): void
    {
        $this->incrementHash('ecommerce_orders_placed_total', json_encode(['payment_method' => $paymentMethod]));
    }

    public function incrementFlashSaleOversellAttempt(int $variantId): void
    {
        $this->incrementHash('ecommerce_flash_sale_oversell_attempts_total', json_encode(['variant_id' => (string) $variantId]));
    }

    public function incrementCartMerge(string $outcome = 'merged'): void
    {
        $this->incrementHash('ecommerce_cart_merges_total', json_encode(['outcome' => $outcome]));
    }

    public function incrementAuthBlocklistHit(string $reason = 'revoked'): void
    {
        $this->incrementHash('ecommerce_auth_blocklist_hits_total', json_encode(['reason' => $reason]));
    }

    public function incrementWorkerJobFailure(string $queue = 'default'): void
    {
        $this->incrementHash('worker_job_failures_total', json_encode(['queue' => $queue]));
    }

    public function render(): string
    {
        $lines = [];

        $lines = array_merge($lines, $this->renderCounter(
            'http_requests_total',
            'Total HTTP requests processed by Laravel.',
            $this->getHash('http_requests_total'),
        ));

        $lines = array_merge($lines, $this->renderHistogram(
            'http_request_duration_seconds',
            'HTTP request duration histogram in seconds.',
            $this->getHash('http_request_duration_seconds_bucket'),
            $this->getHash('http_request_duration_seconds_sum'),
            $this->getHash('http_request_duration_seconds_count'),
        ));

        $lines = array_merge($lines, $this->renderCounter(
            'ecommerce_orders_placed_total',
            'Total confirmed e-commerce orders placed.',
            $this->getHash('ecommerce_orders_placed_total'),
        ));

        $lines = array_merge($lines, $this->renderCounter(
            'ecommerce_flash_sale_oversell_attempts_total',
            'Flash-sale reservation attempts blocked due to insufficient stock.',
            $this->getHash('ecommerce_flash_sale_oversell_attempts_total'),
        ));

        $lines = array_merge($lines, $this->renderCounter(
            'ecommerce_cart_merges_total',
            'Guest-to-user cart merge executions.',
            $this->getHash('ecommerce_cart_merges_total'),
        ));

        $lines = array_merge($lines, $this->renderCounter(
            'ecommerce_auth_blocklist_hits_total',
            'Requests rejected by JWT Redis blocklist or token version mismatch.',
            $this->getHash('ecommerce_auth_blocklist_hits_total'),
        ));

        $lines = array_merge($lines, $this->renderCounter(
            'worker_job_failures_total',
            'Total failed queue/worker jobs.',
            $this->getHash('worker_job_failures_total'),
        ));

        // Live RabbitMQ queue depths (best-effort via management API)
        $depths = $this->fetchRabbitMqQueueDepths();
        $lines[] = '# HELP rabbitmq_queue_depth Current ready message depth per RabbitMQ queue.';
        $lines[] = '# TYPE rabbitmq_queue_depth gauge';
        if (empty($depths)) {
            $lines[] = 'rabbitmq_queue_depth{queue="unknown"} 0';
        } else {
            foreach ($depths as $queueName => $depth) {
                $lines[] = sprintf('rabbitmq_queue_depth{queue="%s"} %d', $this->escape($queueName), $depth);
            }
        }

        // Stuck pending orders gauge (best-effort from core_db)
        $stuckCount = 0;
        try {
            $stuckCount = Order::where('status', 'PENDING')
                ->where('created_at', '<=', now()->subMinutes(30))
                ->count();
        } catch (Throwable) {
            // Safe if DB not migrated yet
        }
        $lines[] = '# HELP ecommerce_stuck_pending_orders Orders stuck in PENDING state for over 30 minutes.';
        $lines[] = '# TYPE ecommerce_stuck_pending_orders gauge';
        $lines[] = "ecommerce_stuck_pending_orders {$stuckCount}";

        return implode("\n", $lines)."\n";
    }

    /**
     * @return array<string, int>
     */
    private function fetchRabbitMqQueueDepths(): array
    {
        if (! config('rabbitmq.enabled', false)) {
            return [];
        }

        try {
            $host = config('rabbitmq.host', 'rabbitmq');
            $mgmtPort = env('RABBITMQ_MGMT_PORT', 15672);
            $user = config('rabbitmq.user', 'guest');
            $pass = config('rabbitmq.password', 'guest');

            $response = Http::timeout(1)
                ->withBasicAuth($user, $pass)
                ->get("http://{$host}:{$mgmtPort}/api/queues");

            if (! $response->successful()) {
                return [];
            }

            $depths = [];
            foreach ($response->json() ?? [] as $queue) {
                if (isset($queue['name'])) {
                    $depths[(string) $queue['name']] = (int) ($queue['messages'] ?? 0);
                }
            }

            return $depths;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<int, string>
     */
    private function renderCounter(string $name, string $help, array $values): array
    {
        $out = ["# HELP {$name} {$help}", "# TYPE {$name} counter"];
        foreach ($values as $labelJson => $val) {
            $labels = $this->formatLabels(json_decode((string) $labelJson, true) ?: []);
            $out[] = "{$name}{$labels} ".(float) $val;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $buckets
     * @param  array<string, mixed>  $sums
     * @param  array<string, mixed>  $counts
     * @return array<int, string>
     */
    private function renderHistogram(string $name, string $help, array $buckets, array $sums, array $counts): array
    {
        $out = ["# HELP {$name} {$help}", "# TYPE {$name} histogram"];
        foreach ($buckets as $labelJson => $val) {
            $labels = $this->formatLabels(json_decode((string) $labelJson, true) ?: []);
            $out[] = "{$name}_bucket{$labels} ".(float) $val;
        }
        foreach ($sums as $labelJson => $val) {
            $labels = $this->formatLabels(json_decode((string) $labelJson, true) ?: []);
            $out[] = "{$name}_sum{$labels} ".(float) $val;
        }
        foreach ($counts as $labelJson => $val) {
            $labels = $this->formatLabels(json_decode((string) $labelJson, true) ?: []);
            $out[] = "{$name}_count{$labels} ".(float) $val;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $labels
     */
    private function formatLabels(array $labels): string
    {
        if (empty($labels)) {
            return '';
        }
        $parts = [];
        foreach ($labels as $k => $v) {
            $parts[] = sprintf('%s="%s"', $k, $this->escape((string) $v));
        }

        return '{'.implode(',', $parts).'}';
    }

    private function escape(string $value): string
    {
        return str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $value);
    }

    private function incrementHash(string $metric, string $field, int $by = 1): void
    {
        $key = self::PREFIX.$metric;
        try {
            if (config('cache.default') === 'redis') {
                Redis::connection('default')->hincrby($key, $field, $by);

                return;
            }
        } catch (Throwable) {
            // Fall through to Cache
        }

        $data = Cache::get($key, []);
        $data[$field] = ($data[$field] ?? 0) + $by;
        Cache::forever($key, $data);
    }

    private function incrementFloatHash(string $metric, string $field, float $by): void
    {
        $key = self::PREFIX.$metric;
        try {
            if (config('cache.default') === 'redis') {
                Redis::connection('default')->hincrbyfloat($key, $field, $by);

                return;
            }
        } catch (Throwable) {
            // Fall through to Cache
        }

        $data = Cache::get($key, []);
        $data[$field] = ($data[$field] ?? 0.0) + $by;
        Cache::forever($key, $data);
    }

    /**
     * @return array<string, mixed>
     */
    private function getHash(string $metric): array
    {
        $key = self::PREFIX.$metric;
        try {
            if (config('cache.default') === 'redis') {
                return Redis::connection('default')->hgetall($key) ?: [];
            }
        } catch (Throwable) {
            // Fall through to Cache
        }

        $data = Cache::get($key, []);

        return is_array($data) ? $data : [];
    }
}
