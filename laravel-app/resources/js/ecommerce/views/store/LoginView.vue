<script setup>
import { ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAuthStore } from '../../stores/auth';
import { useCartStore } from '../../stores/cart';
import { useUiStore } from '../../stores/ui';
import AuthCard from '../../components/AuthCard.vue';
import { errorMessage } from '../../lib/format';

const auth = useAuthStore();
const cart = useCartStore();
const ui = useUiStore();
const route = useRoute();
const router = useRouter();

const email = ref('');
const password = ref('');
const error = ref('');
const loading = ref(false);

const DEMO_ACCOUNTS = [
    { label: 'Customer', email: 'customer@example.com' },
    { label: 'Super Admin', email: 'admin@example.com' },
];

const useDemo = (account) => {
    email.value = account.email;
    password.value = 'password';
};

const submit = async () => {
    error.value = '';
    loading.value = true;
    try {
        const data = await auth.login(email.value, password.value);
        // The server merged any guest cart into the account during sign-in.
        if (data.cart) cart.setCart(data.cart);
        else await cart.fetchCart();
        (data.merge_notices ?? []).forEach((notice) => ui.toast(notice, 'info', 6000));
        ui.toast(`Welcome back, ${auth.user?.name?.split(' ')[0] ?? 'friend'}`, 'success');
        router.replace(route.query.redirect || { name: 'store.home' });
    } catch (e) {
        error.value = errorMessage(e, 'Sign-in failed. Please try again.');
    } finally {
        loading.value = false;
    }
};
</script>

<template>
    <AuthCard title="Sign in" subtitle="Your cart comes with you.">
        <form class="space-y-4" @submit.prevent="submit">
            <div>
                <label for="email" class="mb-1 block text-sm font-medium">Email</label>
                <input id="email" v-model="email" type="email" class="field" autocomplete="email" required data-testid="login-email">
            </div>
            <div>
                <label for="password" class="mb-1 block text-sm font-medium">Password</label>
                <input id="password" v-model="password" type="password" class="field" autocomplete="current-password" required data-testid="login-password">
            </div>
            <p v-if="error" class="rounded-lg bg-pink-50 p-3 text-sm text-sale" role="alert">{{ error }}</p>
            <button type="submit" class="btn btn-primary w-full" :disabled="loading" data-testid="login-submit">
                {{ loading ? 'Signing in…' : 'Sign in' }}
            </button>
        </form>
        <p class="mt-5 text-center text-sm text-slate-600">
            New to haat.?
            <router-link :to="{ name: 'store.register', query: route.query }" class="font-semibold text-brand-700 hover:underline">Create an account</router-link>
        </p>

        <template #after>
            <div class="mt-4 rounded-xl border border-dashed border-slate-300 p-4 text-sm text-slate-600">
                <p class="font-semibold text-ink">Demo accounts (password: <code>password</code>)</p>
                <div class="mt-2 flex flex-wrap gap-2">
                    <button v-for="a in DEMO_ACCOUNTS" :key="a.email" type="button" class="rounded-lg bg-white px-3 py-1.5 text-xs ring-1 ring-slate-200 hover:ring-brand-400"
                            @click="useDemo(a)">
                        {{ a.label }} · {{ a.email }}
                    </button>
                </div>
            </div>
        </template>
    </AuthCard>
</template>
