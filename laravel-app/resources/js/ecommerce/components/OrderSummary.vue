<script setup>
import { money } from '../lib/format';

defineProps({
    pricing: { type: Object, required: true },
});
</script>

<template>
    <dl class="space-y-2 text-sm" data-testid="order-summary">
        <div class="flex justify-between"><dt class="text-slate-600">Subtotal</dt><dd>{{ money(pricing.subtotal) }}</dd></div>
        <div v-if="pricing.discount_total > 0" class="flex justify-between text-brand-700">
            <dt>Discount <span v-if="pricing.coupon">({{ pricing.coupon.code }})</span></dt>
            <dd>−{{ money(pricing.discount_total) }}</dd>
        </div>
        <div class="flex justify-between"><dt class="text-slate-600">VAT</dt><dd>{{ money(pricing.tax_total) }}</dd></div>
        <div class="flex justify-between">
            <dt class="text-slate-600">Delivery</dt>
            <dd :class="{ 'font-semibold text-brand-700': pricing.shipping_total === 0 }">
                {{ pricing.shipping_total === 0 ? 'Free' : money(pricing.shipping_total) }}
            </dd>
        </div>
        <div class="flex justify-between border-t border-slate-100 pt-3 text-base font-extrabold">
            <dt>Total</dt><dd data-testid="grand-total">{{ money(pricing.grand_total) }}</dd>
        </div>
    </dl>
</template>
