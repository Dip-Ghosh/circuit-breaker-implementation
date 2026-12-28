<?php

namespace App\Modules;

use App\Modules\Notification\Services\RabbitMqPublisher;
use App\Modules\Observability\Services\PrometheusMetricsService;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class EcommerceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(RabbitMqPublisher::class);
        $this->app->singleton(PrometheusMetricsService::class);
    }

    public function boot(PrometheusMetricsService $metrics): void
    {
        // Log slow SQL queries (> 200ms) for Kibana/Sentry APM visibility
        DB::listen(function ($query): void {
            if ($query->time > 200) {
                Log::warning('Slow SQL query detected', [
                    'connection' => $query->connectionName,
                    'duration_ms' => round($query->time, 2),
                    'sql' => $query->sql,
                ]);
            }
        });

        // Track failed queue jobs in Prometheus + forward to Sentry if configured
        Queue::failing(function (JobFailed $event) use ($metrics): void {
            $queueName = (string) ($event->job->getQueue() ?? 'default');
            $metrics->incrementWorkerJobFailure($queueName);

            Log::error('Queue worker job failed', [
                'connection' => $event->connectionName,
                'queue' => $queueName,
                'job' => $event->job->resolveName(),
                'exception' => $event->exception->getMessage(),
            ]);

            if (app()->bound('sentry') && config('sentry.dsn')) {
                \Sentry\captureException($event->exception);
            }
        });
    }
}
