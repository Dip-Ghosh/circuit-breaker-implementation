<?php

namespace App\Application\Catalog;

use App\Infrastructure\Persistence\MongoDB\CatalogDatabase;
use App\Infrastructure\Resilience\CircuitBreaker\CircuitBreaker;
use App\Infrastructure\Search\ElasticsearchSyncService;
use App\Models\Category;
use App\Models\InventoryItem;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use MongoDB\BSON\Regex;
use MongoDB\Collection;
use Throwable;

/**
 * Product listing and search for the storefront.
 *
 * Either engine only decides WHICH products match and in what order;
 * ProductPresenter then builds every card, so Elasticsearch and the
 * MongoDB fallback always return identical card shapes.
 *
 * Elasticsearch sits behind a circuit breaker: after 3 failures in a minute
 * it is skipped for 30 seconds, so an outage costs one fast fallback per
 * request instead of a timeout on every page.
 */
class ProductSearchService
{
    public const SORTS = ['relevance', 'price_asc', 'price_desc', 'newest', 'name'];

    /** Case-insensitive, natural ordering for names and brands. */
    private const COLLATION = ['locale' => 'en', 'strength' => 2];

    /** @var array<int, float>|null */
    private ?array $flashPrices = null;

    public function __construct(
        private readonly ElasticsearchSyncService $elasticsearch,
        private readonly ProductPresenter $presenter,
    ) {}

    /**
     * @param  array{q?: ?string, category?: ?string, brand?: ?string, min_price?: mixed, max_price?: mixed, sort?: ?string, page?: mixed, per_page?: mixed}  $input
     * @return array<string, mixed>
     */
    public function search(array $input): array
    {
        $page = max(1, (int) ($input['page'] ?? 1));
        $perPage = min(60, max(1, (int) ($input['per_page'] ?? 24)));

        $filters = [
            'q' => trim((string) ($input['q'] ?? '')) ?: null,
            'category_slugs' => $this->categorySlugs($input['category'] ?? null),
            'brands' => array_values(array_filter(array_map('trim', explode(',', (string) ($input['brand'] ?? ''))))),
            'min_price' => is_numeric($input['min_price'] ?? null) ? (float) $input['min_price'] : null,
            'max_price' => is_numeric($input['max_price'] ?? null) ? (float) $input['max_price'] : null,
            'sort' => in_array($input['sort'] ?? null, self::SORTS, true) ? $input['sort'] : 'relevance',
        ];

        // A category slug that matches nothing returns an empty page, not everything.
        if (($input['category'] ?? null) && $filters['category_slugs'] === []) {
            return $this->response('mongodb', [], 0, $page, $perPage, $this->emptyFacets());
        }

        $breaker = new CircuitBreaker('elasticsearch', failureThreshold: 3, windowSeconds: 60, openSeconds: 30);

        [$engine, $ids, $total] = $breaker->call(
            function () use ($filters, $page, $perPage) {
                $result = $this->elasticsearch->searchIds($filters, ($page - 1) * $perPage, $perPage);

                return ['elasticsearch', $result['ids'], $result['total']];
            },
            fn (Throwable $e) => ['mongodb', ...$this->databaseIds($filters, $page, $perPage)],
        );

        return $this->response(
            $engine,
            $this->presenter->cardsForIds($ids),
            $total,
            $page,
            $perPage,
            $this->facets($filters),
        );
    }

    /**
     * MongoDB fallback: same filters, sorts and paging as Elasticsearch.
     *
     * @param  array<string, mixed>  $filters
     * @return array{0: array<int, int>, 1: int}
     */
    private function databaseIds(array $filters, int $page, int $perPage): array
    {
        $match = $this->filter($filters);
        $total = $this->products()->countDocuments($match);

        $pipeline = [['$match' => $match]];

        // Sort by the price the shopper sees: a running flash price beats the base price.
        if (in_array($filters['sort'], ['price_asc', 'price_desc'], true)) {
            $pipeline[] = ['$addFields' => ['effective_price' => $this->effectivePriceExpression()]];
        }

        $direction = $filters['sort'] === 'price_desc' ? -1 : 1;
        $pipeline[] = ['$sort' => match ($filters['sort']) {
            'price_asc', 'price_desc' => ['effective_price' => $direction, '_id' => 1],
            'newest' => ['created_at' => -1, '_id' => -1],
            'name' => ['name' => 1, '_id' => 1],
            default => ['is_featured' => -1, 'name' => 1, '_id' => 1],
        }];
        $pipeline[] = ['$skip' => ($page - 1) * $perPage];
        $pipeline[] = ['$limit' => $perPage];
        $pipeline[] = ['$project' => ['_id' => 1]];

        $ids = [];
        foreach ($this->products()->aggregate($pipeline, ['collation' => self::COLLATION]) as $row) {
            $ids[] = (int) $row['_id'];
        }

        return [$ids, $total];
    }

    /**
     * MongoDB filter for active products matching every filter except sort
     * and paging.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function filter(array $filters, bool $withBrand = true): array
    {
        $and = [['status' => 'active']];

        if ($filters['q']) {
            foreach (preg_split('/\s+/', $filters['q']) as $term) {
                $regex = new Regex(preg_quote($term, '/'), 'i');
                $and[] = ['$or' => [['name' => $regex], ['brand' => $regex], ['variants.sku' => $regex]]];
            }
        }

        if ($filters['category_slugs']) {
            $categoryIds = Category::query()->whereIn('slug', $filters['category_slugs'])->pluck('id')
                ->map(fn ($id) => (int) $id)->all();
            $and[] = ['category_id' => ['$in' => $categoryIds]];
        }

        if ($withBrand && $filters['brands']) {
            $and[] = ['brand' => ['$in' => $filters['brands']]];
        }

        if ($filters['min_price'] !== null || $filters['max_price'] !== null) {
            $range = array_filter([
                '$gte' => $filters['min_price'],
                '$lte' => $filters['max_price'],
            ], fn ($v) => $v !== null);

            $inRange = fn (float $price) => ($filters['min_price'] === null || $price >= $filters['min_price'])
                && ($filters['max_price'] === null || $price <= $filters['max_price']);
            $flashInRange = array_keys(array_filter($this->flashPrices(), $inRange));

            $or = [['variants' => ['$elemMatch' => ['is_active' => true, 'price' => $range]]]];
            // A product on flash sale matches on the price it is selling at now.
            if ($flashInRange !== []) {
                $or[] = ['_id' => ['$in' => $flashInRange]];
            }
            $and[] = ['$or' => $or];
        }

        return ['$and' => $and];
    }

    /**
     * Lowest running flash price per product. Flash prices live with stock in
     * core_db (PostgreSQL), products in MongoDB, so they cannot be joined in
     * one query; only a handful ever run, so they are read once per request.
     *
     * @return array<int, float> product id => price
     */
    private function flashPrices(): array
    {
        if ($this->flashPrices !== null) {
            return $this->flashPrices;
        }

        $byVariant = InventoryItem::query()->activeFlashSale()
            ->whereHas('warehouse', fn (EloquentBuilder $w) => $w->where('is_active', true))
            ->get(['product_variant_id', 'flash_price'])
            ->groupBy('product_variant_id')
            ->map(fn ($rows) => (float) $rows->min('flash_price'));

        $prices = [];
        foreach (Product::variantsByIds($byVariant->keys()->all()) as $variant) {
            $flash = $byVariant[$variant->id];
            if ($variant->isActive && $flash < $variant->price) {
                $productId = $variant->productId();
                $prices[$productId] = min($prices[$productId] ?? INF, $flash);
            }
        }

        return $this->flashPrices = $prices;
    }

    /**
     * Aggregation expression for a product's cheapest selling price: the
     * stored min_price, or its flash price when that is lower.
     *
     * @return array<string, mixed>|string
     */
    private function effectivePriceExpression(): array|string
    {
        $flash = $this->flashPrices();
        if ($flash === []) {
            return '$min_price';
        }

        $branches = [];
        foreach ($flash as $productId => $price) {
            $branches[] = ['case' => ['$eq' => ['$_id', $productId]], 'then' => ['$min' => ['$min_price', $price]]];
        }

        return ['$switch' => ['branches' => $branches, 'default' => '$min_price']];
    }

    /**
     * Brand counts for the sidebar, ignoring the brand filter itself so a
     * shopper can tick several brands.
     *
     * @param  array<string, mixed>  $filters
     * @return array{brands: array<int, array{name: string, count: int}>}
     */
    private function facets(array $filters): array
    {
        $match = $this->filter($filters, withBrand: false);
        $match['$and'][] = ['brand' => ['$nin' => [null, '']]];

        $brands = [];
        foreach ($this->products()->aggregate([
            ['$match' => $match],
            ['$group' => ['_id' => '$brand', 'count' => ['$sum' => 1]]],
            ['$sort' => ['_id' => 1]],
        ], ['collation' => self::COLLATION]) as $row) {
            $brands[] = ['name' => (string) $row['_id'], 'count' => (int) $row['count']];
        }

        return ['brands' => $brands];
    }

    /** @return array{brands: array<int, mixed>} */
    private function emptyFacets(): array
    {
        return ['brands' => []];
    }

    /**
     * A department slug covers all of its categories.
     *
     * @return array<int, string>
     */
    private function categorySlugs(?string $slug): array
    {
        if (! $slug) {
            return [];
        }

        $category = Category::query()->where('slug', $slug)->where('is_active', true)->first();
        if (! $category) {
            return [];
        }

        return $category->children()->where('is_active', true)->pluck('slug')->prepend($category->slug)->all();
    }

    private function products(): Collection
    {
        return CatalogDatabase::collection('products');
    }

    /**
     * @param  array<int, array<string, mixed>>  $cards
     * @param  array<string, mixed>  $facets
     * @return array<string, mixed>
     */
    private function response(string $engine, array $cards, int $total, int $page, int $perPage, array $facets): array
    {
        return [
            'engine' => $engine,
            'data' => $cards,
            'total' => $total,
            'meta' => [
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
            'facets' => $facets,
        ];
    }
}
