<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A department (no parent) or a category inside one. Collection `categories`.
 *
 * @property int $id
 * @property ?int $parent_id
 * @property string $name
 * @property string $slug
 * @property ?string $description
 * @property bool $is_active
 */
class Category extends CatalogModel
{
    protected $table = 'categories';

    protected $fillable = ['id', 'parent_id', 'name', 'slug', 'description', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'parent_id' => 'integer'];
    }

    protected static function sequence(): string
    {
        return 'categories';
    }

    protected function normalise(): void
    {
        $this->fillMissing(['parent_id' => null, 'description' => null, 'is_active' => true]);
        $this->normaliseBooleans(['is_active']);
        $this->normaliseIntegers(['parent_id']);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'category_id');
    }
}
