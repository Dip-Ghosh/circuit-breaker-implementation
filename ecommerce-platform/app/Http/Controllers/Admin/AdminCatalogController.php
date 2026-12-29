<?php

namespace App\Http\Controllers\Admin;

use App\Application\Catalog\CatalogCacheService;
use App\Domain\Shared\Exceptions\ShopException;
use App\Http\Controllers\Controller;
use App\Infrastructure\Messaging\RabbitMqPublisher;
use App\Infrastructure\Search\ElasticsearchSyncService;
use App\Infrastructure\Search\SemanticProductRepository;
use App\Models\Category;
use App\Models\InventoryItem;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Catalogue management. Products are MongoDB documents with their variants
 * embedded, so a product and all its SKUs are written in one atomic save.
 * Every change is published to RabbitMQ; the es-worker updates Elasticsearch.
 */
class AdminCatalogController extends Controller
{
    public function __construct(
        private readonly RabbitMqPublisher $publisher,
        private readonly CatalogCacheService $cacheService,
        private readonly ElasticsearchSyncService $esSyncService,
        private readonly SemanticProductRepository $semanticRepository,
    ) {}

    public function index(): JsonResponse
    {
        $products = Product::with('category')->orderByDesc('id')->paginate(20);

        return response()->json($products);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string'],
            'status' => ['nullable', 'in:'.implode(',', Product::STATUSES)],
            'is_featured' => ['nullable', 'boolean'],
            'thumbnail_url' => ['nullable', 'url', 'max:512'],
            'metadata' => ['nullable', 'array'],
            ...$this->variantRules('required'),
            'variants.*.initial_stock' => ['nullable', 'integer', 'min:0'],
            'variants.*.warehouse_id' => ['nullable', 'integer'],
        ]);

        $this->assertCategoryExists($validated['category_id'] ?? null);
        $this->assertSkusAreFree($validated['variants']);

        $product = $this->saveOrFail(new Product([
            'category_id' => $validated['category_id'] ?? null,
            'name' => $validated['name'],
            'slug' => Str::slug($validated['name']).'-'.Str::lower(Str::random(5)),
            'brand' => $validated['brand'] ?? null,
            'description' => $validated['description'] ?? null,
            'status' => $validated['status'] ?? 'active',
            'is_featured' => $validated['is_featured'] ?? false,
            'thumbnail_url' => $validated['thumbnail_url'] ?? null,
            'metadata' => $validated['metadata'] ?? null,
            'variants' => $this->variantDocuments($validated['variants']),
        ]));

        // Opening stock lives in core_db, keyed by the variant ids just assigned.
        foreach ($validated['variants'] as $input) {
            if (empty($input['warehouse_id'])) {
                continue;
            }
            $variant = $product->variantModels()->first(fn ($v) => $v->sku === strtoupper($input['sku']));
            InventoryItem::updateOrCreate(
                ['warehouse_id' => (int) $input['warehouse_id'], 'product_variant_id' => $variant->id],
                ['on_hand' => (int) ($input['initial_stock'] ?? 0), 'reserved' => 0, 'version' => 1]
            );
        }

        $this->publisher->publish('catalog.product.created', ['product_id' => $product->id]);
        Cache::forget('catalog:home');

        return response()->json(['data' => $product->fresh()], 201);
    }

    /**
     * Change product fields. When `variants` is sent it replaces the whole
     * list: variants keep their id when their SKU is unchanged, and a variant
     * left out is removed from sale (its stock and order history stay).
     */
    public function update(Request $request, int $productId): JsonResponse
    {
        $product = Product::find($productId) ?? throw ShopException::notFound('Product not found.');

        $validated = $request->validate([
            'category_id' => ['sometimes', 'nullable', 'integer'],
            'name' => ['sometimes', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string'],
            'status' => ['sometimes', 'in:'.implode(',', Product::STATUSES)],
            'is_featured' => ['sometimes', 'boolean'],
            'thumbnail_url' => ['nullable', 'url', 'max:512'],
            'metadata' => ['nullable', 'array'],
            ...$this->variantRules('sometimes'),
        ]);

        if (array_key_exists('category_id', $validated)) {
            $this->assertCategoryExists($validated['category_id']);
        }
        if (isset($validated['variants'])) {
            $this->assertSkusAreFree($validated['variants'], exceptProductId: $product->id);
            $validated['variants'] = $this->variantDocuments($validated['variants']);
        }

        $oldSlug = $product->slug;
        $product->fill($validated);
        $this->saveOrFail($product);

        $this->cacheService->forgetProduct($product);
        Cache::forget("catalog:product:slug:{$oldSlug}");
        Cache::forget('catalog:home');

        $this->publisher->publish('catalog.product.updated', ['product_id' => $product->id]);

        return response()->json(['data' => $product->fresh()]);
    }

    public function reindex(): JsonResponse
    {
        $indexed = $this->esSyncService->reindexAll();

        return response()->json([
            'message' => 'Elasticsearch re-index completed.',
            'indexed_products' => $indexed,
        ]);
    }

    public function updateEmbedding(Request $request, int $productId): JsonResponse
    {
        $product = Product::find($productId) ?? throw ShopException::notFound('Product not found.');

        $validated = $request->validate([
            'embedding' => ['required', 'array'],
            'embedding.*' => ['numeric'],
        ]);

        try {
            $this->semanticRepository->updateEmbedding($product->id, $validated['embedding']);
        } catch (InvalidArgumentException $e) {
            throw ShopException::unprocessable($e->getMessage());
        }

        // The es-worker copies the new vector into the HNSW index.
        $this->publisher->publish('catalog.product.updated', ['product_id' => $product->id]);

        return response()->json([
            'message' => 'Product embedding updated.',
            'product_id' => $product->id,
            'dimensions' => count($validated['embedding']),
        ]);
    }

    /** @return array<string, array<int, string>> */
    private function variantRules(string $presence): array
    {
        return [
            'variants' => [$presence, 'array', 'min:1'],
            'variants.*.sku' => ['required', 'string', 'max:64', 'distinct:ignore_case'],
            'variants.*.title' => ['required', 'string', 'max:255'],
            'variants.*.price' => ['required', 'numeric', 'min:0'],
            'variants.*.compare_at_price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.attributes' => ['nullable', 'array'],
            'variants.*.weight_grams' => ['nullable', 'integer', 'min:0'],
            'variants.*.is_active' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Only the fields a variant document stores.
     *
     * @param  array<int, array<string, mixed>>  $variants
     * @return array<int, array<string, mixed>>
     */
    private function variantDocuments(array $variants): array
    {
        return array_map(fn (array $v) => [
            'sku' => $v['sku'],
            'title' => $v['title'],
            'price' => $v['price'],
            'compare_at_price' => $v['compare_at_price'] ?? null,
            'attributes' => $v['attributes'] ?? [],
            'weight_grams' => $v['weight_grams'] ?? 0,
            'is_active' => $v['is_active'] ?? true,
        ], array_values($variants));
    }

    private function assertCategoryExists(?int $categoryId): void
    {
        if ($categoryId !== null && ! Category::where('id', $categoryId)->exists()) {
            throw ShopException::unprocessable('This category does not exist.');
        }
    }

    /** @param  array<int, array<string, mixed>>  $variants */
    private function assertSkusAreFree(array $variants, ?int $exceptProductId = null): void
    {
        $skus = array_map(fn (array $v) => strtoupper(trim((string) $v['sku'])), $variants);

        $taken = Product::query()->whereIn('variants.sku', $skus)
            ->when($exceptProductId !== null, fn ($q) => $q->where('id', '!=', $exceptProductId))
            ->exists();

        if ($taken) {
            throw ShopException::unprocessable('One or more SKUs are already used by another product.');
        }
    }

    private function saveOrFail(Product $product): Product
    {
        try {
            $product->save();
        } catch (InvalidArgumentException $e) {
            throw ShopException::unprocessable($e->getMessage());
        }

        return $product;
    }
}
