<?php

namespace App\Models;

/**
 * One SKU of a product: a read-only view of an entry in the product
 * document's `variants` array. Change variants through Product::$variants
 * and save the product.
 */
final class ProductVariant
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public readonly int $id,
        public readonly Product $product,
        public readonly string $sku,
        public readonly string $title,
        public readonly float $price,
        public readonly ?float $compareAtPrice,
        public readonly array $attributes,
        public readonly int $weightGrams,
        public readonly bool $isActive,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(Product $product, array $data): self
    {
        return new self(
            id: (int) $data['id'],
            product: $product,
            sku: (string) $data['sku'],
            title: (string) ($data['title'] ?? $data['sku']),
            price: (float) ($data['price'] ?? 0),
            compareAtPrice: isset($data['compare_at_price']) ? (float) $data['compare_at_price'] : null,
            attributes: (array) ($data['attributes'] ?? []),
            weightGrams: (int) ($data['weight_grams'] ?? 0),
            isActive: (bool) ($data['is_active'] ?? true),
        );
    }

    public function productId(): int
    {
        return $this->product->id;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->productId(),
            'sku' => $this->sku,
            'title' => $this->title,
            'price' => $this->price,
            'compare_at_price' => $this->compareAtPrice,
            'attributes' => $this->attributes,
            'weight_grams' => $this->weightGrams,
            'is_active' => $this->isActive,
        ];
    }
}
