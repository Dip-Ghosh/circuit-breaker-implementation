<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Inventory\Models\InventoryItem;
use App\Services\CircuitBreaker\CircuitBreaker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Product listing and search for the storefront.
 *
 * Either engine only decides WHICH products match and in what order;
 * ProductPresenter then builds every card, so Elasticsearch and the
 * PostgreSQL fallback always return identical card shapes.
 *
 * Elasticsearch sits behind a circuit breaker: after 3 failures in a minute
 * it is skipped for 30 seconds, so an outage costs one fast fallback per
 * request instead of a timeout on every page.
 */
class ProductSearchService
{
    public const SORTS = ['relevance', 'price_asc', 'price_desc', 'newest', 'name'];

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
            return $this->response('catalog_db', [], 0, $page, $perPage, $this->emptyFacets());
        }

        $breaker = new CircuitBreaker('elasticsearch', failureThreshold: 3, windowSeconds: 60, openSeconds: 30);

        [$engine, $ids, $total] = $breaker->call(
            function () use ($filters, $page, $perPage) {
                $result = $this->elasticsearch->searchIds($filters, ($page - 1) * $perPage, $perPage);

                return ['elasticsearch', $result['ids'], $result['total']];
            },
            fn (Throwable $e) => ['catalog_db', ...$this->databaseIds($filters, $page, $perPage)],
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
     * @param  array<string, mixed>  $filters
     * @return array{0: array<int, int>, 1: int}
     */
    private function databaseIds(array $filters, int $page, int $perPage): array
    {
        $query = $this->filtered($filters);
        $total = (clone $query)->count();

        // Sort by the price the shopper sees: a running flash price beats the base price.
        [$priceSql, $priceBindings] = $this->effectivePriceSql();

        match ($filters['sort']) {
            'price_asc' => $query->orderByRaw("{$priceSql} asc", $priceBindings)->orderBy('id'),
            'price_desc' => $query->orderByRaw("{$priceSql} desc", $priceBindings)->orderBy('id'),
            'newest' => $query->orderByDesc('created_at')->orderByDesc('id'),
            'name' => $query->orderBy('name'),
            default => $query->orderByDesc('is_featured')->orderBy('name'),
        };

        $ids = $query->forPage($page, $perPage)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return [$ids, $total];
    }

    /** Active products matching every filter except sort and paging. */
    private function filtered(array $filters, bool $withBrand = true): Builder
    {
        $query = Product::query()->select('products.id')->where('status', 'active');

        if ($filters['q']) {
            foreach (preg_split('/\s+/', mb_strtolower($filters['q'])) as $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $query->where(function (Builder $q) use ($like) {
                    $q->whereRaw("LOWER(name) LIKE ? ESCAPE '\\'", [$like])
                        ->orWhereRaw("LOWER(COALESCE(brand, '')) LIKE ? ESCAPE '\\'", [$like])
                        ->orWhereHas('variants', fn (Builder $v) => $v->whereRaw("LOWER(sku) LIKE ? ESCAPE '\\'", [$like]));
                });
            }
        }

        if ($filters['category_slugs']) {
            $query->whereHas('category', fn (Builder $c) => $c->whereIn('slug', $filters['category_slugs']));
        }

        if ($withBrand && $filters['brands']) {
            $query->whereIn('brand', $filters['brands']);
        }

        if ($filters['min_price'] !== null || $filters['max_price'] !== null) {
            $inRange = fn (float $price) => ($filters['min_price'] === null || $price >= $filters['min_price'])
                && ($filters['max_price'] === null || $price <= $filters['max_price']);
            $flashInRange = array_keys(array_filter($this->flashPrices(), $inRange));

            $query->where(function (Builder $q) use ($filters, $flashInRange) {
                $q->whereHas('variants', function (Builder $v) use ($filters) {
                    $v->where('is_active', true);
                    if ($filters['min_price'] !== null) {
                        $v->where('price', '>=', $filters['min_price']);
                    }
                    if ($filters['max_price'] !== null) {
                        $v->where('price', '<=', $filters['max_price']);
                    }
                });
                // A product on flash sale matches on the price it is selling at now.
                if ($flashInRange !== []) {
                    $q->orWhereIn('products.id', $flashInRange);
                }
            });
        }

        return $query;
    }

    /**
     * Lowest running flash price per product. Flash prices live with stock in
     * core_db, products in catalog_db, so they cannot be joined in SQL; there
     * are only ever a handful running, so they are read once per request.
     *
     * @return array<int, float> product id => price
     */
    private function flashPrices(): array
    {
        if ($this->flashPrices !== null) {
            return $this->flashPrices;
        }

        $byVariant = InventoryItem::query()->activeFlashSale()
            ->whereHas('warehouse', fn (Builder $w) => $w->where('is_active', true))
            ->get(['product_variant_id', 'flash_price'])
            ->groupBy('product_variant_id')
            ->map(fn ($rows) => (float) $rows->min('flash_price'));

        $prices = [];
        if ($byVariant->isNotEmpty()) {
            $variants = ProductVariant::query()->whereIn('id', $byVariant->keys())->where('is_active', true)
                ->get(['id', 'product_id', 'price']);
            foreach ($variants as $variant) {
                $flash = $byVariant[$variant->id];
                if ($flash < (float) $variant->price) {
                    $prices[$variant->product_id] = min($prices[$variant->product_id] ?? INF, $flash);
                }
            }
        }

        return $this->flashPrices = $prices;
    }

    /**
     * SQL for a product's cheapest selling price: the lowest active variant
     * price, or its flash price when that is lower.
     *
     * @return array{0: string, 1: array<int, int|float>}
     */
    private function effectivePriceSql(): array
    {
        $base = '(SELECT MIN(pv.price) FROM product_variants pv WHERE pv.product_id = products.id AND pv.is_active = '.$this->true().')';
        $flash = $this->flashPrices();

        if ($flash === []) {
            return [$base, []];
        }

        $cases = implode(' ', array_fill(0, count($flash), 'WHEN ? THEN CAST(? AS DECIMAL(12,2))'));
        $bindings = [];
        foreach ($flash as $productId => $price) {
            array_push($bindings, $productId, $price);
        }
        $flashSql = "(CASE products.id {$cases} END)";

        return ["(CASE WHEN {$flashSql} < {$base} THEN {$flashSql} ELSE {$base} END)", [...$bindings, ...$bindings]];
    }

    /**
     * Brand counts for the sidebar, ignoring the brand filter itself so a
     * shopper can tick several brands.
     *
     * @return array{brands: array<int, array{name: string, count: int}>}
     */
    private function facets(array $filters): array
    {
        $brands = Product::query()
            ->whereIn('id', $this->filtered($filters, withBrand: false))
            ->whereNotNull('brand')
            ->groupBy('brand')
            ->orderBy('brand')
            ->selectRaw('brand as name, COUNT(*) as count')
            ->get()
            ->map(fn ($row) => ['name' => $row->name, 'count' => (int) $row->count])
            ->all();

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

    private function true(): string
    {
        return DB::connection('catalog')->getDriverName() === 'pgsql' ? 'TRUE' : '1';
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
