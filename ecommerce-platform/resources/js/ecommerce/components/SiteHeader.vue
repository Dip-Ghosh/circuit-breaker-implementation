<script setup>
import { ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAuthStore } from '../stores/auth';
import { useCartStore } from '../stores/cart';
import { useUiStore } from '../stores/ui';
import AppIcon from './AppIcon.vue';
import { money } from '../lib/format';

const auth = useAuthStore();
const cart = useCartStore();
const ui = useUiStore();
const route = useRoute();
const router = useRouter();

const query = ref(route.query.q ?? '');
watch(() => route.query.q, (q) => { query.value = q ?? ''; });

const search = () => {
    const q = query.value.trim();
    router.push({ name: 'store.search', query: q ? { q } : {} });
};

const menuOpen = ref(false);
const logout = async () => {
    menuOpen.value = false;
    await auth.logout();
    await cart.fetchCart().catch(() => {});
    router.push({ name: 'store.home' });
};
</script>

<template>
    <header class="sticky top-0 z-40 bg-brand-700 text-white shadow-sm">
        <div class="hidden bg-brand-900 text-xs text-brand-100 sm:block">
            <div class="mx-auto flex max-w-[1440px] items-center justify-between px-4 py-1.5">
                <span class="flex items-center gap-1.5"><AppIcon name="clock" class="h-3.5 w-3.5" /> Delivery in 1–2 hours across Dhaka, Chattogram and Sylhet</span>
                <span>Free delivery on orders over {{ money(cart.freeShippingThreshold) }}</span>
            </div>
        </div>

        <div class="mx-auto flex max-w-[1440px] items-center gap-3 px-4 py-3">
            <button type="button" class="rounded-lg p-2 hover:bg-brand-600 lg:hidden" aria-label="Open categories"
                    data-testid="open-sidebar" @click="ui.openSidebar()">
                <AppIcon name="menu" class="h-6 w-6" />
            </button>

            <router-link :to="{ name: 'store.home' }" class="flex shrink-0 items-center gap-2" aria-label="Haat home">
                <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-accent-400 text-ink">
                    <AppIcon name="basket" class="h-5 w-5" :stroke="2.2" />
                </span>
                <span class="hidden text-xl font-extrabold tracking-tight sm:block">haat<span class="text-accent-300">.</span></span>
            </router-link>

            <form role="search" class="flex flex-1 items-center overflow-hidden rounded-xl bg-white ring-accent-300 focus-within:ring-2"
                  @submit.prevent="search">
                <label for="site-search" class="sr-only">Search products</label>
                <AppIcon name="search" class="ml-3 h-5 w-5 shrink-0 text-slate-400" />
                <input id="site-search" v-model="query" type="search" autocomplete="off" data-testid="search-input"
                       placeholder="Search for rice, eggs, soap…"
                       class="w-full min-w-0 bg-transparent px-3 py-2.5 text-sm text-ink placeholder:text-slate-400 focus:outline-none">
                <button type="submit" class="hidden h-full bg-accent-400 px-5 py-2.5 text-sm font-semibold text-ink hover:bg-accent-500 sm:block">
                    Search
                </button>
            </form>

            <div class="relative hidden md:block">
                <router-link v-if="!auth.isAuthenticated" :to="{ name: 'store.login' }"
                             class="flex items-center gap-2 rounded-lg px-3 py-2 text-sm hover:bg-brand-600" data-testid="sign-in-link">
                    <AppIcon name="user" class="h-5 w-5" />
                    <span class="leading-tight"><span class="block text-[11px] text-brand-100">Hello</span>Sign in</span>
                </router-link>
                <template v-else>
                    <button type="button" class="flex items-center gap-2 rounded-lg px-3 py-2 text-sm hover:bg-brand-600"
                            :aria-expanded="menuOpen" data-testid="account-menu" @click="menuOpen = !menuOpen">
                        <AppIcon name="user" class="h-5 w-5" />
                        <span class="text-left leading-tight"><span class="block text-[11px] text-brand-100">Hello, {{ auth.user?.name?.split(' ')[0] }}</span>Account</span>
                    </button>
                    <div v-if="menuOpen" class="absolute right-0 mt-1 w-52 overflow-hidden rounded-xl bg-white py-1 text-sm text-ink shadow-xl ring-1 ring-slate-200"
                         @click="menuOpen = false">
                        <router-link :to="{ name: 'store.orders' }" class="block px-4 py-2 hover:bg-slate-50">Your orders</router-link>
                        <router-link v-if="auth.canAccessAdmin" to="/admin" class="block px-4 py-2 hover:bg-slate-50">Admin dashboard</router-link>
                        <button type="button" class="block w-full px-4 py-2 text-left hover:bg-slate-50" @click="logout">Sign out</button>
                    </div>
                </template>
            </div>

            <button type="button" class="flex items-center gap-2 rounded-xl bg-brand-800 px-3 py-2 hover:bg-brand-900"
                    data-testid="cart-button" :aria-label="`Cart, ${cart.itemCount} items`" @click="ui.openCart()">
                <span class="relative">
                    <AppIcon name="cart" class="h-6 w-6" />
                    <span class="absolute -top-2 -right-2 flex h-5 min-w-5 items-center justify-center rounded-full bg-accent-400 px-1 text-[11px] font-bold text-ink"
                          data-testid="cart-count">{{ cart.itemCount }}</span>
                </span>
                <span class="hidden text-sm font-semibold sm:block" data-testid="cart-total">{{ money(cart.pricing.grand_total) }}</span>
            </button>
        </div>
    </header>
</template>
