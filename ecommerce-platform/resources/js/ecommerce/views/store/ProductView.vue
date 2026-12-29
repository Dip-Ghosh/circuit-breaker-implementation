<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import api from '../../api';
import ProductArt from '../../components/ProductArt.vue';
import ProductRail from '../../components/ProductRail.vue';
import AddToCartButton from '../../components/AddToCartButton.vue';
import AppIcon from '../../components/AppIcon.vue';
import { money } from '../../lib/format';

const route = useRoute();
const product = ref(null);
const related = ref([]);
const notFound = ref(false);
const variantId = ref(null);

const load = async (slug) => {
    product.value = null;
    notFound.value = false;
    related.value = [];
    try {
        const { data } = await api.get(`/catalog/products/${slug}`);
        product.value = data.data;
        variantId.value = data.data.default_variant_id ?? data.data.variants[0]?.id ?? null;
        document.title = `${data.data.name} · haat.`;
    } catch {
        notFound.value = true;
        return;
    }
    api.get(`/catalog/products/${slug}/related`).then(({ data }) => { related.value = data.data; }).catch(() => {});
};
watch(() => route.params.slug, (slug) => slug && load(slug), { immediate: true });

const variant = computed(() => product.value?.variants.find((v) => v.id === variantId.value) ?? null);
const stock = computed(() => variant.value?.available_stock ?? 0);
</script>

<template>
    <div v-if="notFound" class="card mx-auto mt-10 max-w-md p-10 text-center">
        <AppIcon name="search" class="mx-auto h-10 w-10 text-slate-300" />
        <h1 class="mt-3 text-xl font-bold">We couldn't find that product</h1>
        <p class="mt-1 text-sm text-slate-500">It may have sold out or been removed.</p>
        <router-link :to="{ name: 'store.home' }" class="btn btn-primary mt-5">Back to the shop</router-link>
    </div>

    <div v-else-if="product">
        <nav class="mb-4 flex flex-wrap items-center gap-1 text-sm text-slate-500" aria-label="Breadcrumb">
            <router-link :to="{ name: 'store.home' }" class="hover:text-brand-700">Home</router-link>
            <template v-if="product.department">
                <AppIcon name="chevron" class="h-3.5 w-3.5" />
                <router-link :to="{ name: 'store.category', params: { slug: product.department.slug } }" class="hover:text-brand-700">{{ product.department.name }}</router-link>
            </template>
            <template v-if="product.category">
                <AppIcon name="chevron" class="h-3.5 w-3.5" />
                <router-link :to="{ name: 'store.category', params: { slug: product.category.slug } }" class="hover:text-brand-700">{{ product.category.name }}</router-link>
            </template>
        </nav>

        <div class="card grid gap-8 p-5 md:grid-cols-2 md:p-8">
            <div class="relative mx-auto w-full max-w-md">
                <span v-if="variant?.discount_percent > 0" class="absolute top-3 left-3 z-10 rounded-md bg-sale px-2 py-1 text-xs font-bold text-white">
                    {{ variant.discount_percent }}% off
                </span>
                <ProductArt :icon="product.icon" :name="product.name" :src="product.thumbnail_url" size="lg" />
            </div>

            <div class="flex flex-col">
                <p class="text-sm font-semibold tracking-wide text-brand-700 uppercase">{{ product.brand }}</p>
                <h1 class="mt-1 text-2xl leading-tight font-extrabold sm:text-3xl" data-testid="product-title">{{ product.name }}</h1>

                <div class="mt-4 flex items-baseline gap-3">
                    <span class="text-3xl font-extrabold" data-testid="product-price">{{ money(variant?.effective_price ?? product.price) }}</span>
                    <span v-if="variant?.compare_at_price" class="text-lg text-slate-400 line-through">{{ money(variant.compare_at_price) }}</span>
                    <span v-if="variant?.is_flash_sale" class="inline-flex items-center gap-1 rounded-md bg-accent-400 px-2 py-0.5 text-xs font-bold">
                        <AppIcon name="bolt" class="h-3.5 w-3.5" /> Flash deal
                    </span>
                </div>
                <p class="text-xs text-slate-500">Prices exclude VAT, which is added at checkout.</p>

                <fieldset v-if="product.variants.length > 1" class="mt-6">
                    <legend class="mb-2 text-sm font-bold">Choose a size</legend>
                    <div class="flex flex-wrap gap-2">
                        <label v-for="v in product.variants" :key="v.id"
                               class="cursor-pointer rounded-xl px-4 py-2 text-sm ring-1 transition"
                               :class="v.id === variantId ? 'bg-brand-50 font-semibold text-brand-800 ring-2 ring-brand-500' : 'bg-white ring-slate-200 hover:ring-slate-400'"
                               data-testid="variant-option">
                            <input v-model="variantId" type="radio" class="sr-only" :value="v.id" name="variant">
                            {{ v.title }} · {{ money(v.effective_price) }}
                        </label>
                    </div>
                </fieldset>
                <p v-else-if="variant" class="mt-4 text-sm text-slate-600">Pack size: <strong>{{ variant.title }}</strong></p>

                <p class="mt-5 flex items-center gap-2 text-sm font-medium" data-testid="stock-note"
                   :class="stock > 10 ? 'text-brand-700' : stock > 0 ? 'text-accent-600' : 'text-sale'">
                    <span class="h-2 w-2 rounded-full" :class="stock > 10 ? 'bg-brand-500' : stock > 0 ? 'bg-accent-500' : 'bg-sale'" />
                    {{ stock > 10 ? 'In stock' : stock > 0 ? `Only ${stock} left` : 'Out of stock' }}
                </p>

                <div class="mt-4 max-w-xs" data-testid="buy-box">
                    <AddToCartButton :variant-id="variantId" :name="product.name" :in-stock="stock > 0" :max-quantity="stock" />
                </div>

                <ul class="mt-6 grid gap-2 border-t border-slate-100 pt-5 text-sm text-slate-600">
                    <li class="flex items-center gap-2"><AppIcon name="truck" class="h-5 w-5 text-brand-600" /> Delivered from our nearest warehouse</li>
                    <li class="flex items-center gap-2"><AppIcon name="shield" class="h-5 w-5 text-brand-600" /> Pay on delivery, by bKash or by card</li>
                </ul>

                <div v-if="product.description" class="mt-6">
                    <h2 class="text-sm font-bold">About this product</h2>
                    <p class="mt-1 text-sm leading-6 text-slate-600">{{ product.description }}</p>
                </div>
            </div>
        </div>

        <ProductRail title="You might also like" :products="related" />
    </div>

    <div v-else class="card grid h-[28rem] animate-pulse gap-8 bg-slate-100 p-8 md:grid-cols-2" aria-hidden="true" />
</template>
