<script setup>
import { useCartStore } from '../stores/cart';
import ProductArt from './ProductArt.vue';
import QuantityStepper from './QuantityStepper.vue';
import AppIcon from './AppIcon.vue';
import { money } from '../lib/format';

defineProps({
    line: { type: Object, required: true },
    compact: { type: Boolean, default: false },
});

const cart = useCartStore();
</script>

<template>
    <li class="flex gap-3 py-3" data-testid="cart-line" :data-variant="line.product_variant_id">
        <router-link :to="{ name: 'store.product', params: { slug: line.product_slug } }"
                     class="shrink-0" :class="compact ? 'w-16' : 'w-20'">
            <ProductArt :icon="line.icon || 'basket'" :name="line.product_name" :src="line.thumbnail_url" size="sm" />
        </router-link>
        <div class="flex min-w-0 flex-1 flex-col">
            <div class="flex justify-between gap-2">
                <router-link :to="{ name: 'store.product', params: { slug: line.product_slug } }"
                             class="line-clamp-2 text-sm font-semibold text-ink hover:text-brand-700">
                    {{ line.product_name }}
                </router-link>
                <span class="text-sm font-bold whitespace-nowrap text-ink" data-testid="line-subtotal">{{ money(line.line_subtotal) }}</span>
            </div>
            <p class="text-xs text-slate-500">
                {{ line.title }} · {{ money(line.unit_price) }} each
                <span v-if="line.compare_at_price" class="line-through">{{ money(line.compare_at_price) }}</span>
            </p>
            <p v-if="line.available_stock <= 5" class="text-xs font-medium text-accent-600">
                Only {{ line.available_stock }} left
            </p>
            <div class="mt-2 flex items-center gap-3">
                <QuantityStepper class="w-28" size="sm" :quantity="line.quantity" :max="Math.min(100, line.available_stock)"
                                 :busy="cart.isBusy(line.product_variant_id)" :label="line.product_name"
                                 @increment="cart.increment(line.product_variant_id)"
                                 @decrement="cart.decrement(line.product_variant_id)" />
                <button type="button" class="inline-flex items-center gap-1 text-xs text-slate-500 hover:text-sale"
                        data-testid="remove-line" @click="cart.remove(line.product_variant_id)">
                    <AppIcon name="trash" class="h-3.5 w-3.5" /> Remove
                </button>
            </div>
        </div>
    </li>
</template>
