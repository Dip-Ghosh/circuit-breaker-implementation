<?php

namespace App\Modules\Catalog\Repositories;

use App\Modules\Catalog\Models\Product;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Semantic Search & "Similar Products" repository powered by `pgvector` HNSW cosine distance
 * inside the isolated `catalog_db` database.
 */
class SemanticProductRepository
{
    public const VECTOR_DIMENSION = 1536;

    /**
     * Store or update a normalized 1536-dim embedding vector for a product.
     *
     * @param  array<int, float|int>  $embedding
     */
    public function updateEmbedding(int $productId, array $embedding): void
    {
        $this->assertValidVector($embedding);

        $conn = DB::connection('catalog');
        if ($conn->getDriverName() === 'pgsql') {
            $literal = $this->toPgVectorLiteral($embedding);
            $conn->update('UPDATE products SET embedding = ?::vector, updated_at = NOW() WHERE id = ?', [$literal, $productId]);

            return;
        }

        // SQLite test fallback
        $conn->table('products')
            ->where('id', $productId)
            ->update([
                'embedding' => json_encode(array_map('floatval', $embedding)),
                'updated_at' => now(),
            ]);
    }

    /**
     * Find top-K products semantically closest to a query embedding vector.
     *
     * @param  array<int, float|int>  $queryEmbedding
     * @return array<int, array<string, mixed>>
     */
    public function searchByEmbedding(array $queryEmbedding, int $limit = 10, ?int $excludeProductId = null): array
    {
        $this->assertValidVector($queryEmbedding);
        $limit = min(50, max(1, $limit));

        $conn = DB::connection('catalog');
        if ($conn->getDriverName() === 'pgsql') {
            $literal = $this->toPgVectorLiteral($queryEmbedding);
            $excludeClause = $excludeProductId !== null ? 'AND p.id <> ?' : '';
            $bindings = $excludeProductId !== null
                ? [$literal, $excludeProductId, $literal, $limit]
                : [$literal, $literal, $limit];

            $rows = $conn->select(
                "SELECT p.id, p.name, p.slug, p.brand, p.thumbnail_url,
                        1 - (p.embedding <=> ?::vector) AS similarity_score
                 FROM products p
                 WHERE p.status = 'active'
                   AND p.embedding IS NOT NULL
                   {$excludeClause}
                 ORDER BY p.embedding <=> ?::vector ASC
                 LIMIT ?",
                $bindings
            );

            return array_map(fn ($r) => [
                'id' => (int) $r->id,
                'name' => $r->name,
                'slug' => $r->slug,
                'brand' => $r->brand,
                'thumbnail_url' => $r->thumbnail_url,
                'similarity_score' => round((float) $r->similarity_score, 4),
            ], $rows);
        }

        // Pure-PHP cosine similarity fallback for SQLite unit/feature tests
        $products = Product::query()
            ->where('status', 'active')
            ->whereNotNull('embedding')
            ->when($excludeProductId !== null, fn ($q) => $q->where('id', '!=', $excludeProductId))
            ->get(['id', 'name', 'slug', 'brand', 'thumbnail_url', 'embedding']);

        $scored = [];
        foreach ($products as $product) {
            $vec = is_string($product->embedding)
                ? json_decode($product->embedding, true)
                : $product->embedding;

            if (! is_array($vec) || count($vec) !== count($queryEmbedding)) {
                continue;
            }

            $scored[] = [
                'id' => $product->id,
                'name' => $product->name,
                'slug' => $product->slug,
                'brand' => $product->brand,
                'thumbnail_url' => $product->thumbnail_url,
                'similarity_score' => round($this->cosineSimilarity($queryEmbedding, $vec), 4),
            ];
        }

        usort($scored, fn ($a, $b) => $b['similarity_score'] <=> $a['similarity_score']);

        return array_slice($scored, 0, $limit);
    }

    /**
     * Recommend similar products based on a product's stored pgvector embedding.
     *
     * @return array<int, array<string, mixed>>
     */
    public function similarToProduct(Product $product, int $limit = 6): array
    {
        $conn = DB::connection('catalog');

        if ($conn->getDriverName() === 'pgsql') {
            $row = $conn->selectOne('SELECT embedding::text AS vec FROM products WHERE id = ?', [$product->id]);
            if (! $row || empty($row->vec)) {
                return [];
            }

            $rows = $conn->select(
                "SELECT p.id, p.name, p.slug, p.brand, p.thumbnail_url,
                        1 - (p.embedding <=> ?::vector) AS similarity_score
                 FROM products p
                 WHERE p.status = 'active'
                   AND p.embedding IS NOT NULL
                   AND p.id <> ?
                 ORDER BY p.embedding <=> ?::vector ASC
                 LIMIT ?",
                [$row->vec, $product->id, $row->vec, $limit]
            );

            return array_map(fn ($r) => [
                'id' => (int) $r->id,
                'name' => $r->name,
                'slug' => $r->slug,
                'brand' => $r->brand,
                'thumbnail_url' => $r->thumbnail_url,
                'similarity_score' => round((float) $r->similarity_score, 4),
            ], $rows);
        }

        $vec = is_string($product->embedding)
            ? json_decode($product->embedding, true)
            : $product->embedding;

        if (! is_array($vec) || empty($vec)) {
            return [];
        }

        return $this->searchByEmbedding($vec, $limit, $product->id);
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
     * @param  array<int, float|int>  $embedding
     */
    private function assertValidVector(array $embedding): void
    {
        if (count($embedding) !== self::VECTOR_DIMENSION) {
            throw new InvalidArgumentException(
                'Embedding vector must contain exactly '.self::VECTOR_DIMENSION.' dimensions.'
            );
        }
    }

    /**
     * @param  array<int, float|int>  $embedding
     */
    private function toPgVectorLiteral(array $embedding): string
    {
        return '['.implode(',', array_map(fn ($v) => sprintf('%.8F', (float) $v), $embedding)).']';
    }
}
