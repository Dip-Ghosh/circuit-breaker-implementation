<?php

namespace App\Application\Catalog;

use App\Models\InventoryItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Collection;
use MongoDB\Laravel\Eloquent\Builder;

/**
 * The single place that turns products into the JSON the storefront shows.
 *
 * Listing, search (both engines), home page, related products and the
 * product page all go through here, so a card always has the same fields:
 * variants, live stock and the effective (flash-sale aware) price. Products
 * come from MongoDB with their variants embedded; stock and flash prices come
 * from core_db in one query per call, never per product.
 */
class ProductPresenter
{
    /**
     * Cards for the given product ids, in the order given. Unknown or inactive
     * ids are skipped.
     *
     * @param  array<int, int>  $ids
     * @return array<int, array<string, mixed>>
     */
    public function cardsForIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $products = $this->baseQuery()->whereIn('id', array_map('intval', $ids))->get()->keyBy('id');

        return $this->cards(collect($ids)->map(fn ($id) => $products->get((int) $id))->filter()->values());
    }

    /**
     * @param  Collection<int, Product>  $products  with category loaded
     * @return array<int, array<string, mixed>>
     */
    public function cards(Collection $products): array
    {
        $stock = InventoryItem::stockSummary(
            $products->flatMap(fn (Product $p) => $p->activeVariants()->map(fn (ProductVariant $v) => $v->id))->all()
        );

        return $products->map(fn (Product $p) => $this->card($p, $stock))->values()->all();
    }

    /** Full product page payload: the card plus description and metadata. */
    public function detail(Product $product): array
    {
        $product->loadMissing('category.parent');
        $stock = InventoryItem::stockSummary($product->activeVariants()->map(fn (ProductVariant $v) => $v->id)->all());

        return $this->card($product, $stock) + [
            'description' => $product->description,
            'metadata' => $product->metadata ?? [],
            'department' => $product->category?->parent ? [
                'name' => $product->category->parent->name,
                'slug' => $product->category->parent->slug,
            ] : null,
        ];
    }

    /**
     * Active products with what a card needs, ready for further filtering.
     *
     * @return Builder<Product>
     */
    public function baseQuery()
    {
        return Product::query()->with('category')->where('status', 'active');
    }

    /**
     * @param  array<int, array{available: int, flash_price: ?float}>  $stock
     * @return array<string, mixed>
     */
    private function card(Product $product, array $stock): array
    {
        $variants = $product->activeVariants()->map(fn (ProductVariant $v) => $this->variant($v, $stock))->values();

        // The default variant is the cheapest one in stock, else the cheapest.
        $default = $variants->firstWhere('available_stock', '>', 0) ?? $variants->first();
        $metadata = $product->metadata ?? [];

        return [
            'id' => $product->id,
            'name' => $product->name,
            'slug' => $product->slug,
            'brand' => $product->brand,
            'is_featured' => (bool) $product->is_featured,
            'thumbnail_url' => $product->thumbnail_url,
            'icon' => $metadata['icon'] ?? null,
            'unit' => $default['title'] ?? ($metadata['unit'] ?? null),
            'category' => $product->category ? [
                'id' => $product->category->id,
                'name' => $product->category->name,
                'slug' => $product->category->slug,
            ] : null,
            'price' => $default['effective_price'] ?? 0.0,
            'compare_at_price' => $default['compare_at_price'] ?? null,
            'discount_percent' => $default['discount_percent'] ?? 0,
            'is_flash_sale' => (bool) ($default['is_flash_sale'] ?? false),
            'in_stock' => $variants->contains(fn ($v) => $v['available_stock'] > 0),
            'default_variant_id' => $default['id'] ?? null,
            'variants' => $variants->all(),
        ];
    }

    /**
     * @param  array<int, array{available: int, flash_price: ?float}>  $stock
     * @return array<string, mixed>
     */
    private function variant(ProductVariant $variant, array $stock): array
    {
        $price = $variant->price;
        $flash = $stock[$variant->id]['flash_price'] ?? null;
        $isFlash = $flash !== null && $flash < $price;
        $effective = $isFlash ? $flash : $price;

        // What the shopper is saving against: the list price during a flash
        // sale, otherwise the "was" price when one is set and higher.
        $compareAt = $variant->compareAtPrice;
        $reference = max($price, $compareAt ?? 0.0);
        $was = $reference > $effective ? $reference : null;

        return [
            'id' => $variant->id,
            'sku' => $variant->sku,
            'title' => $variant->title,
            'price' => $price,
            'compare_at_price' => $was,
            'effective_price' => $effective,
            'discount_percent' => $was ? (int) round((1 - $effective / $was) * 100) : 0,
            'is_flash_sale' => $isFlash,
            'attributes' => $variant->attributes,
            'available_stock' => (int) ($stock[$variant->id]['available'] ?? 0),
        ];
    }
}
