<script setup>
import { computed } from 'vue';
import ProductArt from './ProductArt.vue';
import AddToCartButton from './AddToCartButton.vue';
import AppIcon from './AppIcon.vue';
import { money } from '../lib/format';

const props = defineProps({
    product: { type: Object, required: true },
});

const variant = computed(() => props.product.variants?.find((v) => v.id === props.product.default_variant_id)
    ?? props.product.variants?.[0] ?? null);
const unit = computed(() => variant.value?.title || props.product.unit);
const link = computed(() => ({ name: 'store.product', params: { slug: props.product.slug } }));
</script>

<template>
    <article class="group card relative flex h-full flex-col p-3 transition hover:-translate-y-0.5 hover:shadow-lg hover:shadow-slate-200/70"
             data-testid="product-card" :data-product="product.slug">
        <div class="absolute top-4 left-4 z-10 flex flex-col items-start gap-1">
            <span v-if="product.discount_percent > 0"
                  class="rounded-md bg-sale px-1.5 py-0.5 text-[11px] font-bold text-white">
                {{ product.discount_percent }}% off
            </span>
            <span v-if="product.is_flash_sale"
                  class="inline-flex items-center gap-0.5 rounded-md bg-accent-400 px-1.5 py-0.5 text-[11px] font-bold text-ink">
                <AppIcon name="bolt" class="h-3 w-3" /> Flash deal
            </span>
        </div>

        <router-link :to="link" class="block" :aria-label="product.name">
            <ProductArt :icon="product.icon" :name="product.name" :src="product.thumbnail_url"
                        :class="{ 'opacity-50 grayscale': !product.in_stock }" />
        </router-link>

        <div class="mt-3 flex flex-1 flex-col">
            <p class="text-[11px] font-medium tracking-wide text-slate-500 uppercase">{{ product.brand }}</p>
            <router-link :to="link" class="mt-0.5 line-clamp-2 min-h-10 text-sm leading-5 font-semibold text-ink hover:text-brand-700">
                {{ product.name }}
            </router-link>
            <p class="mt-0.5 text-xs text-slate-500">{{ unit }}</p>

            <div class="mt-2 flex items-baseline gap-1.5">
                <span class="text-base font-bold text-ink" data-testid="price">{{ money(product.price) }}</span>
                <span v-if="product.compare_at_price" class="text-xs text-slate-400 line-through">
                    {{ money(product.compare_at_price) }}
                </span>
            </div>

            <div class="mt-auto pt-3">
                <AddToCartButton :variant-id="product.default_variant_id" :name="product.name"
                                 :in-stock="product.in_stock" :max-quantity="variant?.available_stock" />
            </div>
        </div>
    </article>
</template>
