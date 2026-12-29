<script setup>
import AppIcon from './AppIcon.vue';

/** − qty + control. Emits; the parent decides what a change means. */
const props = defineProps({
    quantity: { type: Number, required: true },
    max: { type: Number, default: 100 },
    busy: { type: Boolean, default: false },
    size: { type: String, default: 'md' }, // sm | md
    label: { type: String, default: 'item' },
});

const emit = defineEmits(['increment', 'decrement']);
</script>

<template>
    <div class="flex items-center justify-between rounded-lg bg-brand-600 text-white"
         :class="[size === 'sm' ? 'h-8' : 'h-10', { 'opacity-75': busy }]"
         data-testid="quantity-stepper" role="group" :aria-label="`Quantity of ${label}`">
        <button type="button" class="flex h-full w-9 items-center justify-center rounded-l-lg hover:bg-brand-700 disabled:opacity-50"
                :disabled="busy" :aria-label="quantity === 1 ? `Remove ${label}` : `One less ${label}`"
                data-testid="decrement" @click="emit('decrement')">
            <AppIcon :name="quantity === 1 ? 'trash' : 'minus'" class="h-4 w-4" />
        </button>
        <span class="min-w-6 text-center text-sm font-semibold tabular-nums" aria-live="polite" data-testid="quantity">
            {{ quantity }}
        </span>
        <button type="button" class="flex h-full w-9 items-center justify-center rounded-r-lg hover:bg-brand-700 disabled:opacity-50"
                :disabled="busy || quantity >= max" :aria-label="`One more ${label}`"
                data-testid="increment" @click="emit('increment')">
            <AppIcon name="plus" class="h-4 w-4" />
        </button>
    </div>
</template>
