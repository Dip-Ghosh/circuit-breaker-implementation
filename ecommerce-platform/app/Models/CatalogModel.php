<?php

namespace App\Models;

use App\Infrastructure\Persistence\MongoDB\CatalogSequence;
use MongoDB\Laravel\Eloquent\Model;

/**
 * Base for catalogue documents in MongoDB (catalog_db).
 *
 * Ids are integers from CatalogSequence instead of ObjectIds, so the rest of
 * the platform (PostgreSQL core_db, Elasticsearch, analytics_dw) refers to
 * products, variants and categories by number.
 *
 * MongoDB stores values as given, and Eloquent casts only apply when reading,
 * so subclasses normalise types in normalise() before every save: a boolean
 * saved as 1 would not match a query for true.
 */
abstract class CatalogModel extends Model
{
    protected $connection = 'catalog';

    public $incrementing = false;

    protected $keyType = 'int';

    /** Name of the id sequence in the `counters` collection. */
    abstract protected static function sequence(): string;

    protected static function booted(): void
    {
        static::creating(function (CatalogModel $model) {
            if ($model->getKey() === null) {
                $model->setAttribute('id', CatalogSequence::next(static::sequence()));
            }
        });

        static::saving(fn (CatalogModel $model) => $model->normalise());
    }

    protected function normalise(): void {}

    /**
     * Give every optional field a value, so each document has the same keys
     * (strict mode refuses to read a missing attribute).
     *
     * @param  array<string, mixed>  $defaults
     */
    protected function fillMissing(array $defaults): void
    {
        foreach ($defaults as $key => $value) {
            if (! array_key_exists($key, $this->attributes)) {
                $this->attributes[$key] = $value;
            }
        }
    }

    /** @param  array<int, string>  $keys */
    protected function normaliseBooleans(array $keys): void
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $this->attributes)) {
                $this->attributes[$key] = (bool) $this->attributes[$key];
            }
        }
    }

    /** @param  array<int, string>  $keys */
    protected function normaliseIntegers(array $keys): void
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $this->attributes) && $this->attributes[$key] !== null) {
                $this->attributes[$key] = (int) $this->attributes[$key];
            }
        }
    }
}
