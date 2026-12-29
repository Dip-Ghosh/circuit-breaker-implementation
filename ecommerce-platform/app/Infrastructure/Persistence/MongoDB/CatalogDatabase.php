<?php

namespace App\Infrastructure\Persistence\MongoDB;

use Illuminate\Support\Facades\DB;
use MongoDB\Collection;
use MongoDB\Database;
use MongoDB\Laravel\Connection;

/**
 * Typed access to the MongoDB catalogue (the `catalog` connection), for the
 * queries Eloquent does not express well: aggregations, atomic counters and
 * bulk writes.
 */
final class CatalogDatabase
{
    public static function connection(): Connection
    {
        $connection = DB::connection('catalog');
        if (! $connection instanceof Connection) {
            throw new \LogicException('The catalog connection must use the mongodb driver.');
        }

        return $connection;
    }

    public static function database(): Database
    {
        return self::connection()->getDatabase();
    }

    public static function collection(string $name): Collection
    {
        return self::connection()->getCollection($name);
    }
}
