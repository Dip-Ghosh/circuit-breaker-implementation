<script setup>
import { ref } from 'vue';
import { useAuthStore } from '../stores/auth';
import { useCartStore } from '../stores/cart';
import { useRouter } from 'vue-router';

const auth = useAuthStore();
const cart = useCartStore();
const router = useRouter();

const email = ref('');
const password = ref('');
const error = ref('');
const loading = ref(false);

const submit = async () => {
    error.value = '';
    loading.value = true;
    try {
        const data = await auth.login(email.value, password.value);
        // Hydrate merged cart returned directly inside the login response!
        cart.setFromServer(data.cart, data.merge_notices || []);
        router.push(auth.canAccessAdmin ? '/admin' : '/store');
    } catch (e) {
        error.value = e.response?.data?.message || 'Login failed.';
    } finally {
        loading.value = false;
    }
};
</script>

<template>
    <div class="max-w-md mx-auto bg-white rounded-xl border border-slate-200 p-8 shadow-sm">
        <h1 class="text-2xl font-semibold text-slate-900 mb-1">Sign In</h1>
        <p class="text-sm text-slate-500 mb-6">
            Your guest cart will merge automatically upon sign-in.
        </p>

        <form @submit.prevent="submit" class="space-y-4">
            <div>
                <label class="block text-sm font-medium text-slate-700 mb-1">Email</label>
                <input v-model="email" type="email" required class="w-full px-3 py-2 border rounded-lg text-sm" />
            </div>
            <div>
                <label class="block text-sm font-medium text-slate-700 mb-1">Password</label>
                <input v-model="password" type="password" required class="w-full px-3 py-2 border rounded-lg text-sm" />
            </div>
            <p v-if="error" class="text-sm text-rose-600">{{ error }}</p>
            <button :disabled="loading" type="submit" class="w-full py-2.5 rounded-lg bg-indigo-600 text-white font-medium text-sm hover:bg-indigo-700">
                {{ loading ? 'Signing in...' : 'Sign In' }}
            </button>
        </form>
    </div>
</template>
