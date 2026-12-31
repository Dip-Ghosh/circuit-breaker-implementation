<?php

namespace App\Shared\Messaging;

use Illuminate\Support\Str;

/**
 * The id that ties one customer action together across services (CONTRACTS §2.1): the request's
 * X-Correlation-ID, or the correlation id of the event being handled. Every outgoing call, event and
 * log line carries it. A value that does not match the contract's pattern is replaced, never echoed.
 */
final class CorrelationContext
{
    private const PATTERN = '/^[A-Za-z0-9._:-]{8,128}$/';

    private static ?string $id = null;

    public static function set(?string $id): void
    {
        self::$id = self::isValid($id) ? $id : null;
    }

    public static function get(): string
    {
        return self::$id ??= (string) Str::uuid();
    }

    public static function current(): ?string
    {
        return self::$id;
    }

    public static function clear(): void
    {
        self::$id = null;
    }

    public static function isValid(?string $id): bool
    {
        return $id !== null && preg_match(self::PATTERN, $id) === 1;
    }
}
