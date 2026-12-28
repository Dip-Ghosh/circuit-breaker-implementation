<?php

namespace App\Modules\Observability\Logging;

use Illuminate\Log\Logger;
use Monolog\Formatter\JsonFormatter;

/**
 * Configures a Laravel Monolog channel to output single-line JSON with sensitive data redaction
 * ready for Fluent Bit / Filebeat ingestion into Elasticsearch (`logs-laravel-*`).
 */
class JsonLogTap
{
    public function __invoke(Logger $logger): void
    {
        $processor = new RedactSensitiveDataProcessor();
        $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_NEWLINES, true);

        foreach ($logger->getHandlers() as $handler) {
            $handler->setFormatter($formatter);
            $handler->pushProcessor($processor);
        }
    }
}
