<?php

namespace App\Modules\Catalog\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Repositories\SemanticProductRepository;
use App\Modules\Catalog\Services\CatalogCacheService;
use App\Modules\Catalog\Services\ProductPresenter;
use App\Modules\Catalog\Services\ProductSearchService;
use App\Modules\Shared\Exceptions\ShopException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class CatalogController extends Controller
{
    public function __construct(
        private readonly CatalogCacheService $cacheService,
        private readonly ProductSearchService $searchService,
        private readonly ProductPresenter $presenter,
        private readonly SemanticProductRepository $semanticRepository,
    ) {}

    /** Listing and search: filters, sort, paging and brand facets. */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', 'string', 'max:140'],
            'brand' => ['nullable', 'string', 'max:500'],
            'min_price' => ['nullable', 'numeric', 'min:0'],
            'max_price' => ['nullable', 'numeric', 'min:0'],
            'sort' => ['nullable', Rule::in(ProductSearchService::SORTS)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        return response()->json($this->searchService->search($validated));
    }

    /**
     * Home page in one request: featured products, running flash deals and a
     * row of products per department.
     */
    public function home(): JsonResponse
    {
        $payload = Cache::remember('catalog:home', 60, function () {
            $featured = $this->presenter->cards(
                $this->presenter->baseQuery()->where('is_featured', true)->orderBy('name')->limit(12)->get()
            );

            $departments = Category::query()
                ->whereNull('parent_id')->where('is_active', true)->orderBy('id')
                ->with(['children' => fn ($q) => $q->where('is_active', true)])
                ->get()
                ->map(fn (Category $dept) => [
                    'name' => $dept->name,
                    'slug' => $dept->slug,
                    'products' => $this->presenter->cards(
                        $this->presenter->baseQuery()
                            ->whereIn('category_id', $dept->children->pluck('id')->push($dept->id))
                            ->orderByDesc('is_featured')->orderBy('name')->limit(10)->get()
                    ),
                ])
                ->filter(fn ($dept) => $dept['products'] !== [])
                ->values()
                ->all();

            $flashDeals = collect($departments)->flatMap(fn ($d) => $d['products'])
                ->merge($featured)
                ->filter(fn ($card) => $card['is_flash_sale'])
                ->unique('id')->values()->take(12)->all();

            return ['featured' => $featured, 'flash_deals' => $flashDeals, 'departments' => $departments];
        });

        return response()->json($payload);
    }

    public function show(string $slug): JsonResponse
    {
        $product = $this->cacheService->getProductBySlug($slug)
            ?? throw ShopException::notFound('Product not found.');

        return response()->json(['data' => $product]);
    }

    /** More from the same category, for the product page. */
    public function related(string $slug): JsonResponse
    {
        $product = Product::where('slug', $slug)->where('status', 'active')->first()
            ?? throw ShopException::notFound('Product not found.');

        $cards = $this->presenter->cards(
            $this->presenter->baseQuery()
                ->where('category_id', $product->category_id)
                ->where('id', '!=', $product->id)
                ->orderByDesc('is_featured')->orderBy('name')->limit(10)->get()
        );

        return response()->json(['data' => $cards]);
    }

    /** Departments with their categories and active product counts, for the sidebar. */
    public function categories(): JsonResponse
    {
        $counts = Product::query()->where('status', 'active')
            ->selectRaw('category_id, COUNT(*) as total')->groupBy('category_id')
            ->pluck('total', 'category_id');

        $all = Category::query()->where('is_active', true)->orderBy('id')
            ->get(['id', 'parent_id', 'name', 'slug', 'description']);

        $tree = $all->whereNull('parent_id')->map(function (Category $dept) use ($all, $counts) {
            $children = $all->where('parent_id', $dept->id)->map(fn (Category $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'slug' => $c->slug,
                'product_count' => (int) ($counts[$c->id] ?? 0),
            ])->values();

            return [
                'id' => $dept->id,
                'parent_id' => null,
                'name' => $dept->name,
                'slug' => $dept->slug,
                'description' => $dept->description,
                'product_count' => (int) ($counts[$dept->id] ?? 0) + $children->sum('product_count'),
                'children' => $children->all(),
            ];
        })->values();

        return response()->json(['data' => $tree]);
    }

    public function similar(string $slug): JsonResponse
    {
        $product = Product::where('slug', $slug)->where('status', 'active')->first()
            ?? throw ShopException::notFound('Product not found.');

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
            throw ShopException::unprocessable($e->getMessage());
        }

        return response()->json([
            'engine' => 'pgvector',
            'data' => $results,
        ]);
    }
}
