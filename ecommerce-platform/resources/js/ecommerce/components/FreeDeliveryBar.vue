<script setup>
import { useCartStore } from '../stores/cart';
import AppIcon from './AppIcon.vue';
import { money } from '../lib/format';

const cart = useCartStore();
</script>

<template>
    <div class="rounded-xl bg-brand-50 p-3" data-testid="free-delivery">
        <p class="flex items-center gap-2 text-sm text-brand-800">
            <AppIcon name="truck" class="h-5 w-5 shrink-0" />
            <span v-if="cart.amountToFreeShipping > 0">
                Add <strong>{{ money(cart.amountToFreeShipping) }}</strong> more for free delivery
            </span>
            <span v-else><strong>You have free delivery</strong> on this order</span>
        </p>
        <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-brand-100" role="progressbar"
             :aria-valuenow="cart.freeShippingProgress" aria-valuemin="0" aria-valuemax="100" aria-label="Progress to free delivery">
            <div class="h-full rounded-full bg-brand-500 transition-all" :style="{ width: `${cart.freeShippingProgress}%` }" />
        </div>
    </div>
</template>
