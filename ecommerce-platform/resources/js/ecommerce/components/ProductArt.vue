<script setup>
import { computed } from 'vue';
import AppIcon from './AppIcon.vue';
import { tint } from '../lib/icons';

/**
 * Product picture: the real thumbnail when there is one, otherwise a soft
 * tile drawn from the product's department icon, so the demo needs no images.
 */
const props = defineProps({
    icon: { type: String, default: 'basket' },
    name: { type: String, default: '' },
    src: { type: String, default: null },
    size: { type: String, default: 'md' }, // sm | md | lg
});

const colours = computed(() => tint(props.icon));
const iconSize = computed(() => ({ sm: 'h-7 w-7', md: 'h-14 w-14', lg: 'h-28 w-28' })[props.size]);
</script>

<template>
    <div class="relative flex aspect-square w-full items-center justify-center overflow-hidden rounded-xl"
         :style="{ backgroundColor: colours[0], color: colours[1] }">
        <img v-if="src" :src="src" :alt="name" class="h-full w-full object-cover" loading="lazy">
        <template v-else>
            <svg class="absolute inset-0 h-full w-full opacity-[0.08]" aria-hidden="true">
                <pattern :id="`dots-${icon}`" width="14" height="14" patternUnits="userSpaceOnUse">
                    <circle cx="2" cy="2" r="1.4" fill="currentColor" />
                </pattern>
                <rect width="100%" height="100%" :fill="`url(#dots-${icon})`" />
            </svg>
            <AppIcon :name="icon" :stroke="1.4" :class="iconSize" class="relative" />
            <span class="sr-only">{{ name }}</span>
        </template>
    </div>
</template>
