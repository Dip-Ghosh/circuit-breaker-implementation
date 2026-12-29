<?php

namespace App\Infrastructure\Search;

use App\Infrastructure\Persistence\MongoDB\CatalogDatabase;
use App\Infrastructure\Resilience\CircuitBreaker\CircuitBreaker;
use App\Models\Product;
use InvalidArgumentException;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Collection;
use Throwable;

/**
 * Semantic search and "similar products".
 *
 * Vectors (1536 dimensions) are stored in MongoDB, collection
 * `product_embeddings` ({ _id: product id, embedding: [...] }), the source of
 * truth. They are copied into the Elasticsearch index as a `dense_vector`
 * with an HNSW cosine index, which answers the nearest-neighbour queries.
 *
 * Elasticsearch sits behind the same circuit breaker as keyword search. When
 * it is down, the fallback scores at most `catalog.vector_fallback_scan_limit`
 * vectors in PHP: slower and capped, but the product page still works.
 */
class SemanticProductRepository
{
    public const VECTOR_DIMENSION = 1536;

    public function __construct(
        private readonly ElasticsearchSyncService $elasticsearch,
    ) {}

    /**
     * Store or replace a product's embedding. Callers publish
     * catalog.product.updated so the search index picks it up.
     *
     * @param  array<int, float|int>  $embedding
     */
    public function updateEmbedding(int $productId, array $embedding): void
    {
        $vector = $this->validVector($embedding);

        $this->collection()->replaceOne(
            ['_id' => $productId],
            ['_id' => $productId, 'embedding' => $vector, 'updated_at' => new UTCDateTime],
            ['upsert' => true],
        );
    }

    /** @return array<int, float>|null */
    public function embeddingFor(int $productId): ?array
    {
        $document = $this->collection()->findOne(['_id' => $productId], ['typeMap' => ['root' => 'array', 'array' => 'array']]);

        return isset($document['embedding']) ? array_map('floatval', (array) $document['embedding']) : null;
    }

    public function deleteEmbedding(int $productId): void
    {
        $this->collection()->deleteOne(['_id' => $productId]);
    }

    /**
     * Top-K active products closest to a query vector.
     *
     * @param  array<int, float|int>  $queryEmbedding
     * @return array{engine: string, data: array<int, array<string, mixed>>}
     */
    public function searchByEmbedding(array $queryEmbedding, int $limit = 10, ?int $excludeProductId = null): array
    {
        $vector = $this->validVector($queryEmbedding);
        $limit = min(50, max(1, $limit));

        $breaker = new CircuitBreaker('elasticsearch', failureThreshold: 3, windowSeconds: 60, openSeconds: 30);

        [$engine, $scores] = $breaker->call(
            fn () => ['elasticsearch', $this->elasticsearch->knnSearch($vector, $limit, $excludeProductId)],
            fn (Throwable $e) => ['mongodb', $this->scanNearest($vector, $limit, $excludeProductId)],
        );

        return ['engine' => $engine, 'data' => $this->withProducts($scores)];
    }

    /**
     * Products closest to this product's own embedding.
     *
     * @return array{engine: string, data: array<int, array<string, mixed>>}
     */
    public function similarToProduct(Product $product, int $limit = 6): array
    {
        $vector = $this->embeddingFor($product->id);
        if ($vector === null) {
            return ['engine' => 'none', 'data' => []];
        }

        return $this->searchByEmbedding($vector, $limit, $product->id);
    }

    /**
     * @param  array<int, float|int>  $a
     * @param  array<int, float|int>  $b
     */
    public function cosineSimilarity(array $a, array $b): float
    {
        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;
        $count = min(count($a), count($b));

        for ($i = 0; $i < $count; $i++) {
            $va = (float) $a[$i];
            $vb = (float) $b[$i];
            $dot += $va * $vb;
            $normA += $va * $va;
            $normB += $vb * $vb;
        }

        if ($normA == 0.0 || $normB == 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($normA) * sqrt($normB));
    }

    /**
     * Fallback: exact cosine over a bounded number of stored vectors.
     *
     * @param  array<int, float>  $vector
     * @return array<int, array{id: int, similarity_score: float}>
     */
    private function scanNearest(array $vector, int $limit, ?int $excludeProductId): array
    {
        $activeIds = Product::query()->where('status', 'active')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $filter = ['_id' => ['$in' => array_values(array_diff($activeIds, [$excludeProductId]))]];

        $cursor = $this->collection()->find($filter, [
            'limit' => (int) config('ecommerce.catalog.vector_fallback_scan_limit', 5000),
            'typeMap' => ['root' => 'array', 'array' => 'array'],
        ]);

        $scored = [];
        foreach ($cursor as $document) {
            $candidate = (array) ($document['embedding'] ?? []);
            if (count($candidate) !== count($vector)) {
                continue;
            }
            $scored[] = ['id' => (int) $document['_id'], 'similarity_score' => round($this->cosineSimilarity($vector, $candidate), 4)];
        }

        usort($scored, fn ($a, $b) => $b['similarity_score'] <=> $a['similarity_score'] ?: $a['id'] <=> $b['id']);

        return array_slice($scored, 0, $limit);
    }

    /**
     * Attach product fields to scored ids, keeping the rank order and
     * dropping products that are no longer active.
     *
     * @param  array<int, array{id: int, similarity_score: float}>  $scores
     * @return array<int, array<string, mixed>>
     */
    private function withProducts(array $scores): array
    {
        $products = Product::query()->whereIn('id', array_column($scores, 'id'))->where('status', 'active')
            ->get()->keyBy('id');

        $results = [];
        foreach ($scores as $score) {
            $product = $products->get($score['id']);
            if ($product === null) {
                continue;
            }
            $results[] = [
                'id' => $product->id,
                'name' => $product->name,
                'slug' => $product->slug,
                'brand' => $product->brand,
                'thumbnail_url' => $product->thumbnail_url,
                'similarity_score' => $score['similarity_score'],
            ];
        }

        return $results;
    }

    /**
     * @param  array<int, float|int>  $embedding
     * @return array<int, float>
     */
    private function validVector(array $embedding): array
    {
        if (count($embedding) !== self::VECTOR_DIMENSION) {
            throw new InvalidArgumentException(
                'Embedding vector must contain exactly '.self::VECTOR_DIMENSION.' dimensions.'
            );
        }

        $vector = array_map('floatval', array_values($embedding));

        // Cosine similarity is undefined for a zero vector, and Elasticsearch rejects it.
        if (array_sum(array_map(fn (float $v) => $v * $v, $vector)) == 0.0) {
            throw new InvalidArgumentException('Embedding vector must not be all zeros.');
        }

        return $vector;
    }

    private function collection(): Collection
    {
        return CatalogDatabase::collection('product_embeddings');
    }
}
