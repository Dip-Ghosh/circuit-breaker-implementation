<script setup>
import { computed } from 'vue';
import { ICONS } from '../lib/icons';

const props = defineProps({
    name: { type: String, required: true },
    stroke: { type: Number, default: 1.8 },
});

const path = computed(() => ICONS[props.name] ?? ICONS.basket);
</script>

<template>
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" :stroke-width="stroke"
         stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path :d="path" />
    </svg>
</template>
