<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Models\Product;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ElasticsearchSyncService
{
    private function baseUrl(): string
    {
        return config('ecommerce.elasticsearch.host', 'http://elasticsearch:9200');
    }

    private function indexName(): string
    {
        return config('ecommerce.elasticsearch.index', 'ecommerce_products');
    }

    public function ensureIndex(): bool
    {
        $url = "{$this->baseUrl()}/{$this->indexName()}";

        try {
            $exists = Http::timeout(config('ecommerce.elasticsearch.timeout', 3))->head($url);
            if ($exists->successful()) {
                return true;
            }

            $response = Http::timeout(5)->put($url, [
                'settings' => [
                    'number_of_shards' => 1,
                    'number_of_replicas' => 0,
                ],
                'mappings' => [
                    'properties' => [
                        'id' => ['type' => 'long'],
                        'name' => ['type' => 'text', 'analyzer' => 'standard'],
                        'slug' => ['type' => 'keyword'],
                        'brand' => ['type' => 'keyword'],
                        'category_slug' => ['type' => 'keyword'],
                        'category_name' => ['type' => 'text'],
                        'description' => ['type' => 'text'],
                        'status' => ['type' => 'keyword'],
                        'is_featured' => ['type' => 'boolean'],
                        'min_price' => ['type' => 'double'],
                        'max_price' => ['type' => 'double'],
                        'skus' => ['type' => 'keyword'],
                        'attributes_flat' => ['type' => 'keyword'],
                        'updated_at' => ['type' => 'date'],
                    ],
                ],
            ]);

            return $response->successful();
        } catch (Throwable $e) {
            Log::warning('Elasticsearch ensureIndex failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    public function indexProduct(int $productId): bool
    {
        $product = Product::with(['category', 'variants'])->find($productId);
        if (! $product) {
            return $this->deleteProduct($productId);
        }

        if ($product->status !== 'active') {
            return $this->deleteProduct($productId);
        }

        $this->ensureIndex();

        $prices = $product->variants->pluck('price')->map(fn ($p) => (float) $p);
        $attributesFlat = [];
        foreach ($product->variants as $variant) {
            foreach (($variant->attributes ?? []) as $k => $v) {
                if (is_scalar($v)) {
                    $attributesFlat[] = "{$k}:{$v}";
                }
            }
        }

        $document = [
            'id' => $product->id,
            'name' => $product->name,
            'slug' => $product->slug,
            'brand' => $product->brand,
            'category_slug' => $product->category?->slug,
            'category_name' => $product->category?->name,
            'description' => $product->description,
            'status' => $product->status,
            'is_featured' => (bool) $product->is_featured,
            'min_price' => $prices->isNotEmpty() ? $prices->min() : 0.0,
            'max_price' => $prices->isNotEmpty() ? $prices->max() : 0.0,
            'skus' => $product->variants->pluck('sku')->values()->all(),
            'attributes_flat' => array_values(array_unique($attributesFlat)),
            'thumbnail_url' => $product->thumbnail_url,
            'updated_at' => $product->updated_at?->toIso8601String(),
        ];

        try {
            $response = Http::timeout(config('ecommerce.elasticsearch.timeout', 3))
                ->put("{$this->baseUrl()}/{$this->indexName()}/_doc/{$product->id}", $document);

            return $response->successful();
        } catch (Throwable $e) {
            Log::warning('Elasticsearch indexProduct failed', [
                'product_id' => $productId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    public function deleteProduct(int $productId): bool
    {
        try {
            $response = Http::timeout(config('ecommerce.elasticsearch.timeout', 3))
                ->delete("{$this->baseUrl()}/{$this->indexName()}/_doc/{$productId}");

            return $response->successful() || $response->status() === 404;
        } catch (Throwable $e) {
            Log::warning('Elasticsearch deleteProduct failed', [
                'product_id' => $productId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Search via Elasticsearch 8 with automatic fallback to catalog_db SQL query.
     *
     * @param  array{q?: string|null, category?: string|null, brand?: string|null, min_price?: float|null, max_price?: float|null, page?: int, per_page?: int}  $filters
     * @return array{engine: string, total: int, data: array<int, array<string, mixed>>}
     */
    public function search(array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(50, max(1, (int) ($filters['per_page'] ?? 12)));
        $from = ($page - 1) * $perPage;

        $must = [['term' => ['status' => 'active']]];
        $filter = [];

        if (! empty($filters['q'])) {
            $must[] = [
                'multi_match' => [
                    'query' => $filters['q'],
                    'fields' => ['name^3', 'description', 'brand^2', 'skus^4', 'category_name'],
                    'fuzziness' => 'AUTO',
                ],
            ];
        }

        if (! empty($filters['category'])) {
            $filter[] = ['term' => ['category_slug' => $filters['category']]];
        }

        if (! empty($filters['brand'])) {
            $filter[] = ['term' => ['brand' => $filters['brand']]];
        }

        if (isset($filters['min_price']) || isset($filters['max_price'])) {
            $range = [];
            if (isset($filters['min_price'])) {
                $range['gte'] = (float) $filters['min_price'];
            }
            if (isset($filters['max_price'])) {
                $range['lte'] = (float) $filters['max_price'];
            }
            $filter[] = ['range' => ['min_price' => $range]];
        }

        try {
            $response = Http::timeout(2)->post("{$this->baseUrl()}/{$this->indexName()}/_search", [
                'from' => $from,
                'size' => $perPage,
                'query' => ['bool' => ['must' => $must, 'filter' => $filter]],
            ]);

            if ($response->successful()) {
                $json = $response->json();
                $hits = $json['hits']['hits'] ?? [];

                return [
                    'engine' => 'elasticsearch',
                    'total' => (int) ($json['hits']['total']['value'] ?? count($hits)),
                    'data' => array_map(fn ($hit) => $hit['_source'], $hits),
                ];
            }
        } catch (Throwable) {
            // Fall through to catalog_db fallback
        }

        return $this->searchDatabaseFallback($filters, $page, $perPage);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{engine: string, total: int, data: array<int, array<string, mixed>>}
     */
    private function searchDatabaseFallback(array $filters, int $page, int $perPage): array
    {
        $query = Product::with(['category', 'variants' => fn ($q) => $q->where('is_active', true)])
            ->where('status', 'active');

        if (! empty($filters['q'])) {
            $q = $filters['q'];
            $query->where(function ($sub) use ($q) {
                $sub->where('name', 'like', "%{$q}%")
                    ->orWhere('description', 'like', "%{$q}%")
                    ->orWhere('brand', 'like', "%{$q}%")
                    ->orWhereHas('variants', fn ($vq) => $vq->where('sku', 'like', "%{$q}%"));
            });
        }

        if (! empty($filters['category'])) {
            $query->whereHas('category', fn ($cq) => $cq->where('slug', $filters['category']));
        }

        if (! empty($filters['brand'])) {
            $query->where('brand', $filters['brand']);
        }

        $total = (clone $query)->count();
        $products = $query->orderByDesc('is_featured')
            ->orderByDesc('id')
            ->skip(($page - 1) * $perPage)
            ->take($perPage)
            ->get();

        $data = $products->map(function (Product $product) {
            $prices = $product->variants->pluck('price')->map(fn ($p) => (float) $p);

            return [
                'id' => $product->id,
                'name' => $product->name,
                'slug' => $product->slug,
                'brand' => $product->brand,
                'category_slug' => $product->category?->slug,
                'category_name' => $product->category?->name,
                'description' => $product->description,
                'is_featured' => (bool) $product->is_featured,
                'min_price' => $prices->isNotEmpty() ? $prices->min() : 0.0,
                'max_price' => $prices->isNotEmpty() ? $prices->max() : 0.0,
                'thumbnail_url' => $product->thumbnail_url,
                'variants_count' => $product->variants->count(),
                'variants' => $product->variants->map(fn ($v) => [
                    'id' => $v->id,
                    'sku' => $v->sku,
                    'title' => $v->title,
                    'price' => (float) $v->price,
                    'attributes' => $v->attributes ?? [],
                ])->values()->all(),
            ];
        })->values()->all();

        return [
            'engine' => 'catalog_db',
            'total' => $total,
            'data' => $data,
        ];
    }

    public function reindexAll(): int
    {
        $this->ensureIndex();
        $count = 0;

        Product::query()->where('status', 'active')->chunkById(100, function ($products) use (&$count) {
            foreach ($products as $product) {
                if ($this->indexProduct($product->id)) {
                    $count++;
                }
            }
        });

        return $count;
    }
}
