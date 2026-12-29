<script setup>
import { onMounted, ref } from 'vue';
import api from '../../api';
import { useCatalogStore } from '../../stores/catalog';
import ProductRail from '../../components/ProductRail.vue';
import AppIcon from '../../components/AppIcon.vue';
import { departmentIcon, tint } from '../../lib/icons';

const catalog = useCatalogStore();
const home = ref(null);
const failed = ref(false);

const load = async () => {
    failed.value = false;
    try {
        home.value = (await api.get('/catalog/home')).data;
    } catch {
        failed.value = true;
    }
};
onMounted(load);
</script>

<template>
    <div>
        <!-- Hero -->
        <section class="relative overflow-hidden rounded-3xl bg-brand-700 px-6 py-8 text-white sm:px-10 sm:py-12">
            <div class="relative z-10 max-w-xl">
                <p class="inline-flex items-center gap-1.5 rounded-full bg-white/15 px-3 py-1 text-xs font-semibold">
                    <AppIcon name="clock" class="h-3.5 w-3.5" /> Delivered in as little as an hour
                </p>
                <h1 class="mt-4 text-3xl leading-tight font-extrabold sm:text-4xl">Your weekly shop,<br>without the queue.</h1>
                <p class="mt-3 text-brand-100">Fresh produce, pantry staples and household essentials from local suppliers.</p>
                <div class="mt-6 flex flex-wrap items-center gap-3">
                    <router-link :to="{ name: 'store.deals' }" class="btn btn-accent">
                        <AppIcon name="bolt" class="h-4 w-4" /> Today's flash deals
                    </router-link>
                    <span class="rounded-lg border border-dashed border-white/40 px-3 py-2 text-sm">
                        New here? Use <strong class="text-accent-300">WELCOME10</strong> for 10% off
                    </span>
                </div>
            </div>
            <svg class="absolute -right-10 -bottom-16 h-80 w-80 text-brand-600 sm:right-6" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="1" aria-hidden="true">
                <path d="M3 9h18l-2 11H5L3 9Zm5 0 4-6 4 6M9 13v4m6-4v4" />
            </svg>
        </section>

        <!-- Departments -->
        <section class="mt-8" aria-labelledby="departments-heading">
            <h2 id="departments-heading" class="mb-3 text-lg font-bold">Shop by department</h2>
            <div class="grid grid-cols-3 gap-3 sm:grid-cols-5 xl:grid-cols-10">
                <router-link v-for="dept in catalog.departments" :key="dept.id"
                             :to="{ name: 'store.category', params: { slug: dept.slug } }"
                             class="card flex flex-col items-center gap-2 p-3 text-center transition hover:-translate-y-0.5 hover:shadow-md"
                             data-testid="department-tile">
                    <span class="flex h-12 w-12 items-center justify-center rounded-2xl"
                          :style="{ backgroundColor: tint(departmentIcon(dept.slug))[0], color: tint(departmentIcon(dept.slug))[1] }">
                        <AppIcon :name="departmentIcon(dept.slug)" class="h-7 w-7" />
                    </span>
                    <span class="text-xs leading-tight font-semibold">{{ dept.name }}</span>
                </router-link>
            </div>
        </section>

        <div v-if="failed" class="card mt-8 p-8 text-center">
            <p class="font-semibold">We couldn't load the shop just now.</p>
            <button type="button" class="btn btn-primary mt-3" @click="load">Try again</button>
        </div>

        <template v-else-if="home">
            <ProductRail title="Flash deals" subtitle="Limited stock at these prices" icon="bolt"
                         :to="{ name: 'store.deals' }" :products="home.flash_deals" />
            <ProductRail title="Popular this week" icon="star" :products="home.featured" />
            <ProductRail v-for="dept in home.departments" :key="dept.slug" :title="dept.name"
                         :icon="departmentIcon(dept.slug)" :to="{ name: 'store.category', params: { slug: dept.slug } }"
                         :products="dept.products" />
        </template>

        <div v-else class="mt-8 grid grid-cols-2 gap-3 sm:grid-cols-4 xl:grid-cols-6" aria-hidden="true">
            <div v-for="n in 12" :key="n" class="card h-72 animate-pulse bg-slate-100" />
        </div>
    </div>
</template>
