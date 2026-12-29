<?php

namespace App\Services;

use Illuminate\Support\Facades\Redis;

class Base62TokenRangeService
{
    private const ALPHABET = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

    private const CODE_LENGTH = 7;

    private const BLOCK_SIZE = 100000;

    private const REDIS_COUNTER_KEY = 'url_shortener:id_block_cursor';

    // Coprime multiplier & offset for scrambling within 62^7 space
    private const MAX_SPACE = 3521614606208; // 62^7

    private const PRIME_MULT = 1580030173;

    private const OFFSET = 918273645123;

    private static int $currentId = 0;

    private static int $blockEnd = 0;

    public function nextCode(): string
    {
        if (self::$currentId >= self::$blockEnd) {
            $end = (int) Redis::incrby(self::REDIS_COUNTER_KEY, self::BLOCK_SIZE);
            self::$blockEnd = $end;
            self::$currentId = $end - self::BLOCK_SIZE;
        }

        $rawId = self::$currentId++;
        $scrambled = $this->scramble($rawId);

        return $this->encodeBase62($scrambled);
    }

    private function scramble(int $id): int
    {
        // Note: On 64-bit PHP, MAX_SPACE (~3.5e12) fits comfortably inside signed int64,
        // but use gmp/bcmath to avoid overflow on intermediate multiplication.
        $prod = bcmul((string) $id, (string) self::PRIME_MULT);
        $sum = bcadd($prod, (string) self::OFFSET);

        return (int) bcmod($sum, (string) self::MAX_SPACE);
    }

    private function encodeBase62(int $num): string
    {
        $base = strlen(self::ALPHABET);
        $result = '';

        do {
            $result = self::ALPHABET[$num % $base].$result;
            $num = intdiv($num, $base);
        } while ($num > 0);

        return str_pad($result, self::CODE_LENGTH, '0', STR_PAD_LEFT);
    }
}
