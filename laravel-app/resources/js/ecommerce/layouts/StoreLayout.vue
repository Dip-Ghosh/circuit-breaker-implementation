<script setup>
import { useAuthStore } from '../stores/auth';
import { useCartStore } from '../stores/cart';
import { useRouter } from 'vue-router';

const auth = useAuthStore();
const cart = useCartStore();
const router = useRouter();

const handleLogout = async () => {
    await auth.logout();
    await cart.fetchCart();
    router.push('/store');
};
</script>

<template>
    <div class="min-h-screen bg-slate-50 flex flex-col">
        <header class="bg-white border-b border-slate-200 sticky top-0 z-30">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between gap-4">
                <div class="flex items-center gap-6">
                    <router-link to="/store" class="text-lg font-semibold tracking-tight text-slate-900">
                        NovaCommerce
                    </router-link>
                    <nav class="hidden sm:flex items-center gap-4 text-sm text-slate-600">
                        <router-link to="/store" class="hover:text-slate-900">Catalog</router-link>
                        <router-link v-if="auth.canAccessAdmin" to="/admin" class="text-indigo-600 font-medium hover:text-indigo-700">
                            Admin Panel
                        </router-link>
                    </nav>
                </div>

                <div class="flex items-center gap-3 text-sm">
                    <router-link to="/store/cart" class="px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 font-medium">
                        Cart ({{ cart.itemCount }})
                    </router-link>

                    <template v-if="auth.isAuthenticated">
                        <span class="hidden md:inline text-slate-600">{{ auth.user?.name }}</span>
                        <button @click="handleLogout" class="px-3 py-1.5 rounded-lg border border-slate-300 hover:bg-slate-100">
                            Logout
                        </button>
                    </template>
                    <router-link v-else to="/store/login" class="px-3 py-1.5 rounded-lg bg-indigo-600 text-white hover:bg-indigo-700">
                        Sign In
                    </router-link>
                </div>
            </div>
        </header>

        <div v-if="cart.mergeNotices.length" class="bg-amber-50 border-b border-amber-200">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 py-2.5 flex items-start justify-between gap-4 text-sm text-amber-900">
                <ul class="space-y-0.5">
                    <li v-for="(notice, i) in cart.mergeNotices" :key="i">{{ notice }}</li>
                </ul>
                <button @click="cart.clearNotices()" class="text-amber-700 hover:underline shrink-0">Dismiss</button>
            </div>
        </div>

        <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 py-8">
            <router-view />
        </main>
    </div>
</template>
