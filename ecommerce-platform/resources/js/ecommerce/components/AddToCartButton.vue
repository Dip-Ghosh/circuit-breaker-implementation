<script setup>
import { computed } from 'vue';
import { useCartStore } from '../stores/cart';
import QuantityStepper from './QuantityStepper.vue';
import AppIcon from './AppIcon.vue';

/**
 * "Add to cart" that becomes a − qty + stepper once the variant is in the cart.
 */
const props = defineProps({
    variantId: { type: Number, default: null },
    name: { type: String, required: true },
    inStock: { type: Boolean, default: true },
    maxQuantity: { type: Number, default: 100 },
    size: { type: String, default: 'md' },
    block: { type: Boolean, default: true },
});

const cart = useCartStore();
const quantity = computed(() => (props.variantId ? cart.quantityOf(props.variantId) : 0));
const busy = computed(() => props.variantId && cart.isBusy(props.variantId));
const max = computed(() => Math.min(100, props.maxQuantity || 100));
</script>

<template>
    <div :class="{ 'w-full': block }">
        <button v-if="!inStock || !variantId" type="button" disabled
                class="btn w-full bg-slate-100 text-slate-500" :class="size === 'sm' ? 'h-8 py-0' : 'h-10 py-0'">
            Out of stock
        </button>
        <button v-else-if="quantity === 0" type="button"
                class="btn btn-primary w-full" :class="size === 'sm' ? 'h-8 py-0 text-xs' : 'h-10 py-0'"
                :disabled="busy" data-testid="add-to-cart" :aria-label="`Add ${name} to cart`"
                @click.stop.prevent="cart.add(variantId, 1, name)">
            <AppIcon name="cart" class="h-4 w-4" />
            <span>{{ busy ? 'Adding…' : 'Add to cart' }}</span>
        </button>
        <QuantityStepper v-else :quantity="quantity" :max="max" :busy="busy" :size="size" :label="name"
                         @click.stop.prevent
                         @increment="cart.increment(variantId)" @decrement="cart.decrement(variantId)" />
    </div>
</template>
