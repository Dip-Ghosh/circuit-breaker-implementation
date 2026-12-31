<?php

declare(strict_types=1);

namespace App\Shared\Messaging;

use Illuminate\Support\Str;

/**
 * The id that ties one customer action together across services (CONTRACTS §2.1). It is set by
 * the HTTP middleware or from the envelope being handled, and copied into every event, outgoing
 * call and log line.
 */
final class CorrelationContext
{
    public const PATTERN = '/^[A-Za-z0-9._:-]{8,128}$/';

    private static ?string $id = null;

    public static function isValid(?string $id): bool
    {
        return $id !== null && preg_match(self::PATTERN, $id) === 1;
    }

    /** Keeps a valid id; anything else is dropped so the next get() mints a fresh one. */
    public static function set(?string $id): void
    {
        self::$id = self::isValid($id) ? $id : null;
    }

    /** The current id, minting one for work that started without one (a scheduled job, a CLI command). */
    public static function get(): string
    {
        return self::$id ??= (string) Str::uuid();
    }

    /** Starts a new action (one per item in a batch job) and returns its id. */
    public static function fresh(): string
    {
        return self::$id = (string) Str::uuid();
    }

    /** The current id without minting one; used by the log processor. */
    public static function peek(): ?string
    {
        return self::$id;
    }

    public static function clear(): void
    {
        self::$id = null;
    }
}
