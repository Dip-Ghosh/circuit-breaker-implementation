<?php

declare(strict_types=1);

namespace App\Shared\Messaging;

/**
 * The id of the event being handled, so every event recorded while handling it carries it as
 * `causation_id` (CONTRACTS §4). Null for work that a customer or a scheduler started.
 */
final class CausationContext
{
    private static ?string $id = null;

    public static function set(?string $id): void
    {
        self::$id = $id !== '' ? $id : null;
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
