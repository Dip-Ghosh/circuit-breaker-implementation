<?php

namespace App\Modules\Catalog\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Repositories\SemanticProductRepository;
use App\Modules\Catalog\Services\CatalogCacheService;
use App\Modules\Catalog\Services\ElasticsearchSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class CatalogController extends Controller
{
    public function __construct(
        private readonly CatalogCacheService $cacheService,
        private readonly ElasticsearchSyncService $searchService,
        private readonly SemanticProductRepository $semanticRepository,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $result = $this->searchService->search([
            'q' => $request->query('q'),
            'category' => $request->query('category'),
            'brand' => $request->query('brand'),
            'min_price' => $request->query('min_price'),
            'max_price' => $request->query('max_price'),
            'page' => (int) $request->query('page', 1),
            'per_page' => (int) $request->query('per_page', 12),
        ]);

        return response()->json($result);
    }

    public function show(string $slug): JsonResponse
    {
        $product = $this->cacheService->getProductBySlug($slug);

        if (! $product) {
            return response()->json(['message' => 'Product not found.'], 404);
        }

        return response()->json(['data' => $product]);
    }

    public function categories(): JsonResponse
    {
        $categories = Category::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'parent_id', 'name', 'slug', 'description']);

        return response()->json(['data' => $categories]);
    }

    public function similar(string $slug): JsonResponse
    {
        $product = Product::where('slug', $slug)->where('status', 'active')->first();
        if (! $product) {
            return response()->json(['message' => 'Product not found.'], 404);
        }

        return response()->json([
            'engine' => 'pgvector',
            'data' => $this->semanticRepository->similarToProduct($product, 6),
        ]);
    }

    public function semanticSearch(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'embedding' => ['required', 'array'],
            'embedding.*' => ['numeric'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        try {
            $results = $this->semanticRepository->searchByEmbedding(
                $validated['embedding'],
                (int) ($validated['limit'] ?? 10),
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'engine' => 'pgvector',
            'data' => $results,
        ]);
    }
}
