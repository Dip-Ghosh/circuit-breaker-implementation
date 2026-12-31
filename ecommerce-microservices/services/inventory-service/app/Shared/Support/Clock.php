<?php

declare(strict_types=1);

namespace App\Shared\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * One notion of time for the service: UTC, millisecond precision.
 *
 * Database values are written as 'Y-m-d H:i:s.v' (UTC) everywhere, so comparisons
 * agree on PostgreSQL (timestamptz(3), session time zone UTC) and on SQLite (text).
 * Redis scripts receive epoch milliseconds computed here, so a hold's expiry is
 * judged by the same clock in Redis and in PostgreSQL.
 */
final class Clock
{
    public const DB_FORMAT = 'Y-m-d H:i:s.v';

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::instance(Carbon::now())->utc();
    }

    /** ISO-8601 UTC with milliseconds: 2026-12-31T10:00:00.000Z (CONTRACTS §2.4). */
    public static function iso(?CarbonInterface $at): ?string
    {
        return $at?->copy()->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    public static function db(CarbonInterface $at): string
    {
        return $at->copy()->utc()->format(self::DB_FORMAT);
    }

    public static function ms(CarbonInterface $at): int
    {
        return (int) $at->copy()->utc()->getTimestampMs();
    }

    public static function fromMs(int $ms): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestampMsUTC($ms);
    }

    /** Parses a stored or ISO timestamp; null stays null. */
    public static function parse(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof CarbonInterface) {
            return CarbonImmutable::instance($value)->utc();
        }

        return CarbonImmutable::parse((string) $value, 'UTC')->utc();
    }
}
