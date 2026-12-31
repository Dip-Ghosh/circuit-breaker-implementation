<?php

declare(strict_types=1);

namespace App\Shared\Messaging;

use Illuminate\Support\Str;

/**
 * The id that ties one customer action together across services (CONTRACTS §2.1):
 * the request's X-Correlation-ID, or the correlation id of the event being handled.
 * Outgoing HTTP calls, outbox envelopes and log lines all carry it.
 */
final class CorrelationContext
{
    public const PATTERN = '/^[A-Za-z0-9._:-]{8,128}$/';

    private static ?string $id = null;

    public static function set(?string $id): void
    {
        self::$id = $id !== null && preg_match(self::PATTERN, $id) === 1 ? $id : null;
    }

    /** The current id, minting one if this unit of work has none yet. */
    public static function get(): string
    {
        return self::$id ??= (string) Str::uuid();
    }

    /** The current id without minting one (for log lines). */
    public static function current(): ?string
    {
        return self::$id;
    }

    public static function clear(): void
    {
        self::$id = null;
    }
}
