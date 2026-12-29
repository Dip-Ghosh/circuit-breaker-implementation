<?php

namespace App\Infrastructure\Observability\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Redacts sensitive fields (passwords, JWTs, refresh tokens, card numbers, secrets)
 * recursively from structured JSON Monolog entries before shipping to Elasticsearch / Kibana.
 */
class RedactSensitiveDataProcessor implements ProcessorInterface
{
    /** @var array<int, string> */
    private const SENSITIVE_KEYS = [
        'password',
        'password_confirmation',
        'current_password',
        'access_token',
        'refresh_token',
        'refresh_token_raw',
        'token',
        'jwt',
        'authorization',
        'cookie',
        'set-cookie',
        'secret',
        'api_key',
        'card_number',
        'cvv',
        'cvc',
        'pan',
        'ecom_refresh_token',
    ];

    public function __invoke(LogRecord $record): LogRecord
    {
        $sanitizedContext = $this->redact($record->context);
        $sanitizedExtra = $this->redact($record->extra);

        $sanitizedMessage = preg_replace(
            '/Bearer\s+[A-Za-z0-9\-._~+\/]+=*/i',
            'Bearer [REDACTED]',
            $record->message
        ) ?? $record->message;

        return $record->with(
            message: $sanitizedMessage,
            context: $sanitizedContext,
            extra: $sanitizedExtra,
        );
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public function redact(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
                $result[$key] = '[REDACTED]';

                continue;
            }

            if (is_array($value)) {
                $result[$key] = $this->redact($value);
            } elseif (is_string($value) && stripos($value, 'Bearer ') !== false) {
                $result[$key] = preg_replace('/Bearer\s+[A-Za-z0-9\-._~+\/]+=*/i', 'Bearer [REDACTED]', $value);
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
