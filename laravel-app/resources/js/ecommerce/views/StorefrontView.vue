<script setup>
import { onMounted, ref } from 'vue';
import api from '../api';
import { useCartStore } from '../stores/cart';

const cart = useCartStore();
const products = ref([]);
const searchQuery = ref('');
const searchEngine = ref('');
const loading = ref(false);
const message = ref('');

const loadProducts = async () => {
    loading.value = true;
    try {
        const { data } = await api.get('/catalog/products', {
            params: { q: searchQuery.value || undefined },
        });
        products.value = data.data || [];
        searchEngine.value = data.engine || '';
    } finally {
        loading.value = false;
    }
};

const addToCart = async (variantId) => {
    if (!variantId) return;
    message.value = '';
    try {
        await cart.addItem(variantId, 1);
        message.value = 'Added item to cart.';
    } catch (e) {
        message.value = e.response?.data?.message || 'Unable to add item.';
    }
};

onMounted(loadProducts);
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold text-slate-900">Product Catalog</h1>
                <p class="text-sm text-slate-500">
                    Powered by isolated <code class="font-mono">catalog_db</code>, Elasticsearch 8 &amp; pgvector.
                    <span v-if="searchEngine" class="ml-1 inline-block px-2 py-0.5 rounded bg-slate-200 text-xs">{{ searchEngine }}</span>
                </p>
            </div>

            <form @submit.prevent="loadProducts" class="flex gap-2">
                <input
                    v-model="searchQuery"
                    type="text"
                    placeholder="Search products or SKU..."
                    class="px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white w-64"
                />
                <button type="submit" class="px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm hover:bg-indigo-700">
                    Search
                </button>
            </form>
        </div>

        <p v-if="message" class="text-sm px-4 py-2 rounded-lg bg-emerald-50 text-emerald-800 border border-emerald-200">
            {{ message }}
        </p>

        <div v-if="loading" class="text-slate-500 text-sm">Loading catalog...</div>

        <div v-else-if="!products.length" class="bg-white rounded-xl border border-slate-200 p-10 text-center text-slate-500">
            No active products found. Add products via the Admin Catalog API.
        </div>

        <div v-else class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-6">
            <article
                v-for="product in products"
                :key="product.id"
                class="bg-white rounded-xl border border-slate-200 p-5 flex flex-col justify-between shadow-sm"
            >
                <div>
                    <div class="text-xs uppercase tracking-wider text-indigo-600 font-medium mb-1">
                        {{ product.category_name || product.brand || 'Featured' }}
                    </div>
                    <h2 class="text-lg font-semibold text-slate-900">{{ product.name }}</h2>
                    <p class="text-sm text-slate-600 mt-1 line-clamp-2">{{ product.description }}</p>
                </div>

                <div class="mt-4 pt-4 border-t border-slate-100 flex items-center justify-between">
                    <div class="text-lg font-semibold text-slate-900">
                        BDT {{ Number(product.min_price || 0).toLocaleString() }}
                    </div>
                    <button
                        v-if="product.variants?.[0]?.id"
                        @click="addToCart(product.variants[0].id)"
                        class="px-3 py-1.5 rounded-lg bg-slate-900 text-white text-sm hover:bg-slate-800"
                    >
                        Add to Cart
                    </button>
                </div>
            </article>
        </div>
    </div>
</template>
