<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api from '../../api';
import { useCatalogStore } from '../../stores/catalog';
import ProductCard from '../../components/ProductCard.vue';
import AppIcon from '../../components/AppIcon.vue';
import { departmentIcon } from '../../lib/icons';

/**
 * One grid for three routes: a category (/store/c/:slug), search results
 * (/store/search?q=) and flash deals (/store/deals). Filters live in the URL,
 * so results can be shared and the back button works.
 */
const route = useRoute();
const router = useRouter();
const catalog = useCatalogStore();

const SORTS = [
    { value: 'relevance', label: 'Best match' },
    { value: 'price_asc', label: 'Price: low to high' },
    { value: 'price_desc', label: 'Price: high to low' },
    { value: 'newest', label: 'Newest' },
    { value: 'name', label: 'Name A–Z' },
];

const result = ref(null);
const loading = ref(false);
const failed = ref(false);
const filtersOpen = ref(false);

const mode = computed(() => route.name); // store.category | store.search | store.deals
const found = computed(() => (mode.value === 'store.category' ? catalog.findBySlug(route.params.slug) : null));
const selectedBrands = computed(() => (route.query.brand ? String(route.query.brand).split(',') : []));
const minPrice = ref(route.query.min_price ?? '');
const maxPrice = ref(route.query.max_price ?? '');

const title = computed(() => {
    if (mode.value === 'store.deals') return 'Flash deals';
    if (mode.value === 'store.search') return route.query.q ? `Results for “${route.query.q}”` : 'All products';
    return found.value?.category.name ?? 'Products';
});

const load = async () => {
    loading.value = true;
    failed.value = false;
    try {
        if (mode.value === 'store.deals') {
            const { data } = await api.get('/catalog/home');
            result.value = { data: data.flash_deals, meta: { total: data.flash_deals.length, page: 1, last_page: 1 }, facets: { brands: [] } };
        } else {
            const params = { ...route.query, per_page: 24 };
            if (mode.value === 'store.category') params.category = route.params.slug;
            result.value = (await api.get('/catalog/products', { params })).data;
        }
    } catch {
        failed.value = true;
    } finally {
        loading.value = false;
    }
};

watch(() => route.fullPath, () => {
    minPrice.value = route.query.min_price ?? '';
    maxPrice.value = route.query.max_price ?? '';
    load();
}, { immediate: true });

const setQuery = (changes) => {
    const query = { ...route.query, ...changes, page: undefined };
    Object.keys(query).forEach((k) => (query[k] === '' || query[k] == null) && delete query[k]);
    router.push({ query });
};

const toggleBrand = (brand) => {
    const set = new Set(selectedBrands.value);
    set.has(brand) ? set.delete(brand) : set.add(brand);
    setQuery({ brand: [...set].join(',') });
};
const applyPrice = () => setQuery({ min_price: minPrice.value, max_price: maxPrice.value });
const clearFilters = () => router.push({ query: route.query.q ? { q: route.query.q } : {} });
const goToPage = (page) => {
    router.push({ query: { ...route.query, page } });
    window.scrollTo({ top: 0, behavior: 'smooth' });
};
const hasFilters = computed(() => selectedBrands.value.length || route.query.min_price || route.query.max_price);
</script>

<template>
    <div>
        <nav class="mb-3 flex items-center gap-1 text-sm text-slate-500" aria-label="Breadcrumb">
            <router-link :to="{ name: 'store.home' }" class="hover:text-brand-700">Home</router-link>
            <template v-if="found && found.department !== found.category">
                <AppIcon name="chevron" class="h-3.5 w-3.5" />
                <router-link :to="{ name: 'store.category', params: { slug: found.department.slug } }" class="hover:text-brand-700">
                    {{ found.department.name }}
                </router-link>
            </template>
            <AppIcon name="chevron" class="h-3.5 w-3.5" />
            <span class="text-ink">{{ title }}</span>
        </nav>

        <div class="flex flex-wrap items-end justify-between gap-3">
            <div class="flex items-center gap-3">
                <span v-if="found" class="hidden h-11 w-11 items-center justify-center rounded-xl bg-brand-50 text-brand-600 sm:flex">
                    <AppIcon :name="departmentIcon(found.department.slug)" class="h-6 w-6" />
                </span>
                <div>
                    <h1 class="text-2xl font-extrabold" data-testid="listing-title">{{ title }}</h1>
                    <p v-if="result" class="text-sm text-slate-500" data-testid="result-count">
                        {{ result.meta.total }} {{ result.meta.total === 1 ? 'product' : 'products' }}
                    </p>
                </div>
            </div>
            <div v-if="mode !== 'store.deals'" class="flex items-center gap-2">
                <button type="button" class="btn btn-ghost md:hidden" @click="filtersOpen = !filtersOpen">Filters</button>
                <label class="text-sm text-slate-500" for="sort">Sort</label>
                <select id="sort" class="field w-auto py-2" :value="route.query.sort || 'relevance'" data-testid="sort"
                        @change="setQuery({ sort: $event.target.value === 'relevance' ? '' : $event.target.value })">
                    <option v-for="s in SORTS" :key="s.value" :value="s.value">{{ s.label }}</option>
                </select>
            </div>
        </div>

        <!-- Subcategory chips -->
        <div v-if="found?.category.children?.length" class="no-scrollbar mt-4 flex gap-2 overflow-x-auto">
            <router-link v-for="child in found.category.children" :key="child.id"
                         :to="{ name: 'store.category', params: { slug: child.slug } }"
                         class="shrink-0 rounded-full bg-white px-4 py-1.5 text-sm font-medium ring-1 ring-slate-200 hover:ring-brand-400">
                {{ child.name }}
            </router-link>
        </div>

        <div class="mt-5 flex gap-6">
            <!-- Filters -->
            <aside v-if="mode !== 'store.deals'" class="w-56 shrink-0 space-y-6 md:block" :class="filtersOpen ? 'block' : 'hidden'"
                   aria-label="Filters" data-testid="filters">
                <div>
                    <h2 class="mb-2 text-sm font-bold">Price (৳)</h2>
                    <form class="flex items-center gap-2" @submit.prevent="applyPrice">
                        <input v-model="minPrice" type="number" min="0" class="field px-2 py-1.5" placeholder="Min" aria-label="Minimum price">
                        <span class="text-slate-400">–</span>
                        <input v-model="maxPrice" type="number" min="0" class="field px-2 py-1.5" placeholder="Max" aria-label="Maximum price">
                        <button type="submit" class="rounded-lg bg-brand-600 p-2 text-white" aria-label="Apply price filter">
                            <AppIcon name="chevron" class="h-4 w-4" />
                        </button>
                    </form>
                </div>
                <div v-if="result?.facets?.brands?.length">
                    <h2 class="mb-2 text-sm font-bold">Brand</h2>
                    <ul class="max-h-72 space-y-1.5 overflow-y-auto pr-1">
                        <li v-for="brand in result.facets.brands" :key="brand.name">
                            <label class="flex cursor-pointer items-center gap-2 text-sm">
                                <input type="checkbox" class="h-4 w-4 rounded accent-brand-600"
                                       :checked="selectedBrands.includes(brand.name)" @change="toggleBrand(brand.name)">
                                <span class="flex-1">{{ brand.name }}</span>
                                <span class="text-xs text-slate-400">{{ brand.count }}</span>
                            </label>
                        </li>
                    </ul>
                </div>
                <button v-if="hasFilters" type="button" class="text-sm font-semibold text-brand-700 hover:underline" @click="clearFilters">
                    Clear filters
                </button>
            </aside>

            <!-- Results -->
            <section class="min-w-0 flex-1" aria-live="polite" :aria-busy="loading">
                <div v-if="failed" class="card p-8 text-center">
                    <p class="font-semibold">We couldn't load these products.</p>
                    <button type="button" class="btn btn-primary mt-3" @click="load">Try again</button>
                </div>
                <div v-else-if="result && !result.data.length" class="card p-10 text-center" data-testid="no-results">
                    <AppIcon name="search" class="mx-auto h-10 w-10 text-slate-300" />
                    <p class="mt-3 font-semibold">No products match</p>
                    <p class="text-sm text-slate-500">Try a different word, or clear the filters.</p>
                </div>
                <div v-else-if="result" class="grid grid-cols-2 gap-3 transition sm:grid-cols-3 xl:grid-cols-4 2xl:grid-cols-5"
                     :class="{ 'opacity-60': loading }" data-testid="product-grid">
                    <ProductCard v-for="product in result.data" :key="product.id" :product="product" />
                </div>
                <div v-else class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-4" aria-hidden="true">
                    <div v-for="n in 8" :key="n" class="card h-72 animate-pulse bg-slate-100" />
                </div>

                <nav v-if="result && result.meta.last_page > 1" class="mt-8 flex items-center justify-center gap-1" aria-label="Pages">
                    <button v-for="page in result.meta.last_page" :key="page" type="button"
                            class="h-9 min-w-9 rounded-lg px-2 text-sm font-semibold"
                            :class="page === result.meta.page ? 'bg-brand-600 text-white' : 'bg-white ring-1 ring-slate-200 hover:bg-slate-50'"
                            :aria-current="page === result.meta.page ? 'page' : undefined" @click="goToPage(page)">
                        {{ page }}
                    </button>
                </nav>
            </section>
        </div>
    </div>
</template>
