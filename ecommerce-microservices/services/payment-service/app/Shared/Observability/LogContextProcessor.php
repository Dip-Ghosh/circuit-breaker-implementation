<?php

declare(strict_types=1);

namespace App\Shared\Observability;

use App\Shared\Messaging\CausationContext;
use App\Shared\Messaging\CorrelationContext;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/** Adds service, correlation_id, causation_id and env to every log line (stderr_json channel). */
final class LogContextProcessor implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(extra: array_merge($record->extra, [
            'service' => (string) config('messaging.service', 'payment-service'),
            'correlation_id' => CorrelationContext::peek(),
            'causation_id' => CausationContext::get(),
            'env' => (string) config('app.env'),
        ]));
    }
}
