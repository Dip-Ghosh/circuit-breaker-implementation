<?php

namespace App\Infrastructure\Persistence\MongoDB;

use MongoDB\Operation\FindOneAndUpdate;

/**
 * Integer id sequences for catalogue documents, kept in the `counters`
 * collection. MongoDB has no auto-increment; integer ids keep the references
 * from core_db (cart items, stock, order lines) plain bigint columns.
 *
 * findOneAndUpdate with $inc is atomic, so concurrent writers never get the
 * same id.
 */
class CatalogSequence
{
    /** Next id in the named sequence. */
    public static function next(string $name): int
    {
        return self::reserve($name, 1);
    }

    /**
     * Reserve a block of $count ids and return the first. Bulk imports use
     * this to avoid one round trip per document.
     */
    public static function reserve(string $name, int $count): int
    {
        $result = CatalogDatabase::collection('counters')->findOneAndUpdate(
            ['_id' => $name],
            ['$inc' => ['seq' => $count]],
            ['upsert' => true, 'returnDocument' => FindOneAndUpdate::RETURN_DOCUMENT_AFTER, 'typeMap' => ['root' => 'array']],
        );

        return (int) $result['seq'] - $count + 1;
    }

    /** Make sure the sequence is at least $value (after importing fixed ids). */
    public static function bumpTo(string $name, int $value): void
    {
        CatalogDatabase::collection('counters')->updateOne(
            ['_id' => $name],
            ['$max' => ['seq' => $value]],
            ['upsert' => true],
        );
    }
}
