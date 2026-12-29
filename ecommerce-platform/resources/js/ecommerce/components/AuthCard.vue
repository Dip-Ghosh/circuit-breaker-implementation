<script setup>
import AppIcon from './AppIcon.vue';

defineProps({ title: { type: String, required: true }, subtitle: { type: String, default: null } });
</script>

<template>
    <div class="mx-auto mt-6 max-w-md">
        <div class="card p-6 sm:p-8">
            <div class="mb-6 text-center">
                <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-accent-400 text-ink"><AppIcon name="basket" class="h-6 w-6" :stroke="2.2" /></span>
                <h1 class="mt-3 text-2xl font-extrabold">{{ title }}</h1>
                <p v-if="subtitle" class="mt-1 text-sm text-slate-500">{{ subtitle }}</p>
            </div>
            <slot />
        </div>
        <slot name="after" />
    </div>
</template>
