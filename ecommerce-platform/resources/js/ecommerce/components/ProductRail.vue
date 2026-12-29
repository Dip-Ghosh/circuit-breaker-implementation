<script setup>
import ProductCard from './ProductCard.vue';
import AppIcon from './AppIcon.vue';

defineProps({
    title: { type: String, required: true },
    subtitle: { type: String, default: null },
    to: { type: [String, Object], default: null },
    products: { type: Array, default: () => [] },
    icon: { type: String, default: null },
});
</script>

<template>
    <section v-if="products.length" class="mt-8" :aria-label="title">
        <div class="mb-3 flex items-end justify-between gap-4">
            <div class="flex items-center gap-2">
                <AppIcon v-if="icon" :name="icon" class="h-5 w-5 text-brand-600" />
                <div>
                    <h2 class="text-lg font-bold text-ink">{{ title }}</h2>
                    <p v-if="subtitle" class="text-sm text-slate-500">{{ subtitle }}</p>
                </div>
            </div>
            <router-link v-if="to" :to="to" class="inline-flex shrink-0 items-center gap-1 text-sm font-semibold text-brand-700 hover:underline">
                See all <AppIcon name="chevron" class="h-4 w-4" />
            </router-link>
        </div>
        <div class="no-scrollbar -mx-1 flex snap-x gap-3 overflow-x-auto px-1 pb-2">
            <div v-for="product in products" :key="product.id" class="w-40 shrink-0 snap-start sm:w-44 lg:w-48">
                <ProductCard :product="product" />
            </div>
        </div>
    </section>
</template>
