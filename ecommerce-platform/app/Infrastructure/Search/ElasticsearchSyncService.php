<?php

namespace App\Infrastructure\Search;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps the Elasticsearch product index in step with MongoDB, and answers
 * keyword and vector (kNN) queries. MongoDB stays the source of truth: the
 * index can always be rebuilt with `php artisan ecommerce:reindex-catalog`.
 */
class ElasticsearchSyncService
{
    /** Mapping of every field. New fields can be added to a live index. */
    private const PROPERTIES = [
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
        // Semantic search and "similar products": HNSW graph, cosine similarity.
        'embedding' => [
            'type' => 'dense_vector',
            'dims' => SemanticProductRepository::VECTOR_DIMENSION,
            'index' => true,
            'similarity' => 'cosine',
            'index_options' => ['type' => 'hnsw', 'm' => 16, 'ef_construction' => 100],
        ],
    ];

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
                // Adds fields introduced since the index was created (for example the
                // embedding vector). Existing field definitions are unchanged.
                return Http::timeout(5)->put("{$url}/_mapping", ['properties' => self::PROPERTIES])->successful();
            }

            $response = Http::timeout(5)->put($url, [
                'settings' => [
                    'number_of_shards' => 1,
                    'number_of_replicas' => 0,
                ],
                'mappings' => ['properties' => self::PROPERTIES],
            ]);

            return $response->successful();
        } catch (Throwable $e) {
            Log::warning('Elasticsearch ensureIndex failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    public function indexProduct(int $productId, bool $ensureIndex = true): bool
    {
        $product = Product::with('category')->find($productId);
        if (! $product || $product->status !== 'active') {
            return $this->deleteProduct($productId);
        }

        if ($ensureIndex) {
            $this->ensureIndex();
        }

        $variants = $product->activeVariants();
        $prices = $variants->map(fn (ProductVariant $v) => $v->price);
        $attributesFlat = [];
        foreach ($variants as $variant) {
            foreach ($variant->attributes as $k => $v) {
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
            'skus' => $variants->map(fn (ProductVariant $v) => $v->sku)->values()->all(),
            'attributes_flat' => array_values(array_unique($attributesFlat)),
            'thumbnail_url' => $product->thumbnail_url,
            'updated_at' => $product->updated_at?->toIso8601String(),
        ];

        $embedding = app(SemanticProductRepository::class)->embeddingFor($product->id);
        if ($embedding !== null) {
            $document['embedding'] = $embedding;
        }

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
     * Find matching product ids in Elasticsearch. Returns ids in rank order
     * plus the total hit count, or throws if Elasticsearch cannot answer, so
     * callers can fall back (see ProductSearchService).
     *
     * @param  array{q?: ?string, category_slugs?: array<int, string>, brands?: array<int, string>, min_price?: ?float, max_price?: ?float, sort?: string}  $filters
     * @return array{ids: array<int, int>, total: int}
     */
    public function searchIds(array $filters, int $from, int $size): array
    {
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
        if (! empty($filters['category_slugs'])) {
            $filter[] = ['terms' => ['category_slug' => array_values($filters['category_slugs'])]];
        }
        if (! empty($filters['brands'])) {
            $filter[] = ['terms' => ['brand' => array_values($filters['brands'])]];
        }
        $range = array_filter([
            'gte' => $filters['min_price'] ?? null,
            'lte' => $filters['max_price'] ?? null,
        ], fn ($v) => $v !== null);
        if ($range !== []) {
            $filter[] = ['range' => ['min_price' => $range]];
        }

        $sort = match ($filters['sort'] ?? 'relevance') {
            'price_asc' => [['min_price' => 'asc']],
            'price_desc' => [['min_price' => 'desc']],
            'newest' => [['updated_at' => 'desc']],
            'name' => [['slug' => 'asc']],
            default => ['_score', ['is_featured' => 'desc']],
        };

        $response = Http::timeout((int) config('ecommerce.elasticsearch.timeout', 3))
            ->post("{$this->baseUrl()}/{$this->indexName()}/_search", [
                'from' => $from,
                'size' => $size,
                '_source' => ['id'],
                'sort' => $sort,
                'query' => ['bool' => ['must' => $must, 'filter' => $filter]],
            ])
            ->throw();

        $hits = $response->json('hits.hits') ?? [];

        return [
            'ids' => array_map(fn ($hit) => (int) ($hit['_source']['id'] ?? $hit['_id']), $hits),
            'total' => (int) ($response->json('hits.total.value') ?? count($hits)),
        ];
    }

    /**
     * Nearest products to a vector, using the HNSW index. Throws if
     * Elasticsearch cannot answer, so the caller can fall back.
     *
     * @param  array<int, float>  $vector
     * @return array<int, array{id: int, similarity_score: float}>
     */
    public function knnSearch(array $vector, int $k, ?int $excludeProductId = null): array
    {
        $filter = [['term' => ['status' => 'active']]];

        $knn = [
            'field' => 'embedding',
            'query_vector' => array_values($vector),
            'k' => $k,
            'num_candidates' => max(100, $k * 10),
            'filter' => $excludeProductId === null
                ? $filter
                : ['bool' => ['filter' => $filter, 'must_not' => [['term' => ['id' => $excludeProductId]]]]],
        ];

        $response = Http::timeout((int) config('ecommerce.elasticsearch.timeout', 3))
            ->post("{$this->baseUrl()}/{$this->indexName()}/_search", [
                'size' => $k,
                '_source' => ['id'],
                'knn' => $knn,
            ])
            ->throw();

        // For cosine, Elasticsearch scores (1 + cosine) / 2; turn it back into the cosine.
        return array_map(fn (array $hit) => [
            'id' => (int) ($hit['_source']['id'] ?? $hit['_id']),
            'similarity_score' => round(2 * (float) $hit['_score'] - 1, 4),
        ], $response->json('hits.hits') ?? []);
    }

    public function reindexAll(): int
    {
        $this->ensureIndex();
        $count = 0;

        Product::query()->where('status', 'active')->orderBy('id')->chunk(200, function ($products) use (&$count) {
            foreach ($products as $product) {
                if ($this->indexProduct($product->id, ensureIndex: false)) {
                    $count++;
                }
            }
        });

        return $count;
    }
}
