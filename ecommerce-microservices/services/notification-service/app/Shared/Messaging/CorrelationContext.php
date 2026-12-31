<?php

namespace App\Shared\Messaging;

use Illuminate\Support\Str;

/**
 * The id that ties one customer action together across services (CONTRACTS
 * section 2.1): the request's X-Correlation-ID, or the correlation_id of the
 * event being handled. Outgoing calls, published events and log lines carry it.
 */
final class CorrelationContext
{
    private const PATTERN = '/^[A-Za-z0-9._:-]{8,128}$/';

    private static ?string $id = null;

    public static function isValid(?string $id): bool
    {
        return $id !== null && preg_match(self::PATTERN, $id) === 1;
    }

    /** Keeps a valid id; anything else is replaced by a fresh UUID v4. */
    public static function set(?string $id): string
    {
        return self::$id = self::isValid($id) ? (string) $id : (string) Str::uuid();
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
}
