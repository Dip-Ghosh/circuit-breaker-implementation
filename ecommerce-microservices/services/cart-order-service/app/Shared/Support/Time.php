<?php

namespace App\Shared\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;

/** CONTRACTS §2.4: every timestamp leaves the service as ISO-8601 UTC with milliseconds. */
final class Time
{
    public static function iso(?DateTimeInterface $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return CarbonImmutable::instance($value)->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    public static function nowIso(): string
    {
        return (string) self::iso(CarbonImmutable::now());
    }

    /** Parses an ISO-8601 string from a peer or event; null when absent or unparseable. */
    public static function parse(mixed $value): ?CarbonInterface
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (\Throwable) {
            return null;
        }
    }
}
