<script setup>
import { computed } from 'vue';

const props = defineProps({ status: { type: String, required: true } });

const LABELS = {
    PENDING: ['Awaiting payment', 'bg-accent-100 text-accent-600'],
    CONFIRMED: ['Confirmed', 'bg-brand-100 text-brand-800'],
    PACKED: ['Packed', 'bg-sky-100 text-sky-800'],
    SHIPPED: ['On the way', 'bg-indigo-100 text-indigo-800'],
    DELIVERED: ['Delivered', 'bg-brand-600 text-white'],
    CANCELLED: ['Cancelled', 'bg-slate-200 text-slate-700'],
    FAILED: ['Payment failed', 'bg-pink-100 text-sale'],
    PARTIALLY_REFUNDED: ['Partly refunded', 'bg-slate-200 text-slate-700'],
    REFUNDED: ['Refunded', 'bg-slate-200 text-slate-700'],
};
const entry = computed(() => LABELS[props.status] ?? [props.status, 'bg-slate-100 text-slate-700']);
</script>

<template>
    <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold" :class="entry[1]" data-testid="order-status">{{ entry[0] }}</span>
</template>
