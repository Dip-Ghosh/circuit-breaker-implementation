<?php

namespace App\Shared\Messaging;

/**
 * The id of the event currently being handled. Events recorded while handling it carry it as
 * `causation_id`, so a chain of reactions can be followed backwards; null for a customer action.
 */
final class CausationContext
{
    private static ?string $id = null;

    public static function set(?string $id): void
    {
        self::$id = $id !== null && $id !== '' ? $id : null;
    }

    public static function get(): ?string
    {
        return self::$id;
    }

    public static function clear(): void
    {
        self::$id = null;
    }
}
