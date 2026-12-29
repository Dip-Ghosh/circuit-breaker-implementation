<?php

namespace App\Infrastructure\Observability\Logging;

use Illuminate\Log\Logger;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Handler\ProcessableHandlerInterface;

/**
 * Configures a Laravel Monolog channel to output single-line JSON with sensitive data redaction
 * ready for Fluent Bit / Filebeat ingestion into Elasticsearch (`logs-laravel-*`).
 */
class JsonLogTap
{
    public function __invoke(Logger $logger): void
    {
        $processor = new RedactSensitiveDataProcessor;
        $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_NEWLINES, true);

        foreach ($logger->getHandlers() as $handler) {
            if ($handler instanceof FormattableHandlerInterface) {
                $handler->setFormatter($formatter);
            }
            if ($handler instanceof ProcessableHandlerInterface) {
                $handler->pushProcessor($processor);
            }
        }
    }
}
