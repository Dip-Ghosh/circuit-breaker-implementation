<?php

namespace App\Models;

use App\Infrastructure\Persistence\MongoDB\CatalogSequence;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * A product document in the `products` collection, with its SKU variants
 * embedded:
 *
 *   { _id: 42, name, slug, brand, description, status, is_featured,
 *     category_id: 7, metadata: {...}, min_price: 95.0,
 *     variants: [ { id: 101, sku, title, price, compare_at_price,
 *                   attributes: { size: "1 kg", colour: ... },
 *                   weight_grams, is_active } ] }
 *
 * The description is stored once per product, each variant only carries what
 * differs (price, attributes). `min_price` (cheapest active variant) is
 * denormalised on save so the database fallback can sort by price.
 * Embeddings for semantic search live in `product_embeddings`, so listing
 * queries never load 1536 floats per product.
 *
 * @property int $id
 * @property ?int $category_id
 * @property string $name
 * @property string $slug
 * @property ?string $brand
 * @property ?string $description
 * @property string $status
 * @property bool $is_featured
 * @property ?string $thumbnail_url
 * @property ?array<string, mixed> $metadata
 * @property array<int, array<string, mixed>> $variants
 * @property ?float $min_price
 * @property-read ?Category $category
 */
class Product extends CatalogModel
{
    public const STATUSES = ['draft', 'active', 'archived'];

    protected $table = 'products';

    protected $fillable = [
        'id',
        'category_id',
        'name',
        'slug',
        'brand',
        'description',
        'status',
        'is_featured',
        'thumbnail_url',
        'metadata',
        'variants',
    ];

    protected function casts(): array
    {
        return [
            'category_id' => 'integer',
            'is_featured' => 'boolean',
            'min_price' => 'float',
        ];
    }

    protected static function sequence(): string
    {
        return 'products';
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    /**
     * Every variant, in stored order.
     *
     * @return Collection<int, ProductVariant>
     */
    public function variantModels(): Collection
    {
        return collect($this->variants ?? [])
            ->map(fn (array $data) => ProductVariant::fromArray($this, $data))
            ->values();
    }

    /**
     * Active variants, cheapest first: what the storefront shows.
     *
     * @return Collection<int, ProductVariant>
     */
    public function activeVariants(): Collection
    {
        return $this->variantModels()
            ->filter(fn (ProductVariant $v) => $v->isActive)
            ->sortBy(fn (ProductVariant $v) => [$v->price, $v->id])
            ->values();
    }

    public function variant(int $variantId): ?ProductVariant
    {
        return $this->variantModels()->first(fn (ProductVariant $v) => $v->id === $variantId);
    }

    /**
     * Variants by id, with their product, in one query. Inactive variants and
     * products are included: callers decide what is sellable.
     *
     * @param  array<int, int|string>  $variantIds
     * @return Collection<int, ProductVariant> keyed by variant id
     */
    public static function variantsByIds(array $variantIds): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $variantIds)));
        if ($ids === []) {
            return collect();
        }

        $wanted = array_flip($ids);

        return static::query()->whereIn('variants.id', $ids)->get()
            ->flatMap(fn (Product $p) => $p->variantModels())
            ->filter(fn (ProductVariant $v) => isset($wanted[$v->id]))
            ->keyBy(fn (ProductVariant $v) => $v->id);
    }

    public static function findVariant(int $variantId): ?ProductVariant
    {
        return static::variantsByIds([$variantId])->get($variantId);
    }

    /** True when the variant exists, is active and its product is on sale. */
    public static function isSellable(?ProductVariant $variant): bool
    {
        return $variant !== null && $variant->isActive && $variant->product->status === 'active';
    }

    protected function normalise(): void
    {
        $this->fillMissing([
            'category_id' => null,
            'brand' => null,
            'description' => null,
            'status' => 'active',
            'is_featured' => false,
            'thumbnail_url' => null,
            'metadata' => null,
            'variants' => [],
        ]);
        $this->normaliseBooleans(['is_featured']);
        $this->normaliseIntegers(['category_id']);

        if (! in_array($this->attributes['status'], self::STATUSES, true)) {
            throw new InvalidArgumentException("Unknown product status '{$this->attributes['status']}'.");
        }

        $this->attributes['variants'] = $this->normaliseVariants($this->attributes['variants'] ?? []);

        $active = array_filter($this->attributes['variants'], fn (array $v) => $v['is_active']);
        $this->attributes['min_price'] = $active === [] ? null : min(array_column($active, 'price'));
    }

    /**
     * Type every field and give new variants an id. A variant saved again
     * with the same SKU keeps its id, because stock and order lines in
     * core_db point at it.
     *
     * @param  array<int, array<string, mixed>>  $variants
     * @return array<int, array<string, mixed>>
     */
    private function normaliseVariants(array $variants): array
    {
        $existingIds = [];
        foreach ((array) ($this->getOriginal('variants') ?? []) as $old) {
            if (isset($old['sku'], $old['id'])) {
                $existingIds[strtoupper((string) $old['sku'])] = (int) $old['id'];
            }
        }

        $seen = [];
        $normalised = [];

        foreach (array_values($variants) as $v) {
            $sku = strtoupper(trim((string) ($v['sku'] ?? '')));
            if ($sku === '') {
                throw new InvalidArgumentException('Every variant needs a SKU.');
            }
            if (isset($seen[$sku])) {
                throw new InvalidArgumentException("SKU {$sku} appears twice in one product.");
            }
            $seen[$sku] = true;

            $id = isset($v['id']) ? (int) $v['id'] : ($existingIds[$sku] ?? CatalogSequence::next('product_variants'));

            $normalised[] = [
                'id' => $id,
                'sku' => $sku,
                'title' => (string) ($v['title'] ?? $sku),
                'price' => round((float) ($v['price'] ?? 0), 2),
                'compare_at_price' => isset($v['compare_at_price']) ? round((float) $v['compare_at_price'], 2) : null,
                'attributes' => (object) ($v['attributes'] ?? []),
                'weight_grams' => (int) ($v['weight_grams'] ?? 0),
                'is_active' => (bool) ($v['is_active'] ?? true),
            ];
        }

        return $normalised;
    }
}
