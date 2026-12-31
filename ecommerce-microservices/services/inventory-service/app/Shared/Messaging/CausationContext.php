<?php

declare(strict_types=1);

namespace App\Shared\Messaging;

/**
 * The id of the event being handled right now. Events recorded while handling
 * it carry it as `causation_id`, so a saga can be traced event by event.
 * Null for a customer action (an HTTP request).
 */
final class CausationContext
{
    private static ?string $id = null;

    public static function set(?string $id): void
    {
        self::$id = $id !== null && $id !== '' ? $id : null;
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
