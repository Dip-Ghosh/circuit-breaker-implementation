<?php

namespace App\Modules\Admin\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Catalog\Repositories\SemanticProductRepository;
use App\Modules\Catalog\Services\CatalogCacheService;
use App\Modules\Catalog\Services\ElasticsearchSyncService;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Notification\Services\RabbitMqPublisher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;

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
        $products = Product::with(['category:id,name,slug', 'variants'])
            ->orderByDesc('id')
            ->paginate(20);

        return response()->json($products);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string'],
            'status' => ['nullable', 'in:draft,active,archived'],
            'is_featured' => ['nullable', 'boolean'],
            'thumbnail_url' => ['nullable', 'url', 'max:512'],
            'metadata' => ['nullable', 'array'],
            'variants' => ['required', 'array', 'min:1'],
            'variants.*.sku' => ['required', 'string', 'max:64'],
            'variants.*.title' => ['required', 'string', 'max:255'],
            'variants.*.price' => ['required', 'numeric', 'min:0'],
            'variants.*.compare_at_price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.attributes' => ['nullable', 'array'],
            'variants.*.initial_stock' => ['nullable', 'integer', 'min:0'],
            'variants.*.warehouse_id' => ['nullable', 'integer'],
        ]);

        $product = Product::create([
            'category_id' => $validated['category_id'] ?? null,
            'name' => $validated['name'],
            'slug' => Str::slug($validated['name']).'-'.Str::lower(Str::random(5)),
            'brand' => $validated['brand'] ?? null,
            'description' => $validated['description'] ?? null,
            'status' => $validated['status'] ?? 'active',
            'is_featured' => $validated['is_featured'] ?? false,
            'thumbnail_url' => $validated['thumbnail_url'] ?? null,
            'metadata' => $validated['metadata'] ?? null,
        ]);

        foreach ($validated['variants'] as $v) {
            $variant = ProductVariant::create([
                'product_id' => $product->id,
                'sku' => strtoupper($v['sku']),
                'title' => $v['title'],
                'price' => $v['price'],
                'compare_at_price' => $v['compare_at_price'] ?? null,
                'attributes' => $v['attributes'] ?? [],
                'is_active' => true,
            ]);

            if (! empty($v['warehouse_id'])) {
                InventoryItem::updateOrCreate(
                    ['warehouse_id' => (int) $v['warehouse_id'], 'product_variant_id' => $variant->id],
                    ['on_hand' => (int) ($v['initial_stock'] ?? 0), 'reserved' => 0, 'version' => 1]
                );
            }
        }

        // Async publish to RabbitMQ -> dedicated `es-worker` updates Elasticsearch 8
        $this->publisher->publish('catalog.product.created', ['product_id' => $product->id]);

        return response()->json(['data' => $product->load('variants')], 201);
    }

    public function update(Request $request, int $productId): JsonResponse
    {
        $product = Product::findOrFail($productId);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string'],
            'status' => ['sometimes', 'in:draft,active,archived'],
            'is_featured' => ['sometimes', 'boolean'],
            'thumbnail_url' => ['nullable', 'url', 'max:512'],
            'metadata' => ['nullable', 'array'],
        ]);

        $product->update($validated);
        $this->cacheService->forgetProduct($product);

        $this->publisher->publish('catalog.product.updated', ['product_id' => $product->id]);

        return response()->json(['data' => $product->fresh('variants')]);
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
        $product = Product::findOrFail($productId);

        $validated = $request->validate([
            'embedding' => ['required', 'array'],
            'embedding.*' => ['numeric'],
        ]);

        try {
            $this->semanticRepository->updateEmbedding($product->id, $validated['embedding']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Product pgvector embedding updated.',
            'product_id' => $product->id,
            'dimensions' => count($validated['embedding']),
        ]);
    }
}
