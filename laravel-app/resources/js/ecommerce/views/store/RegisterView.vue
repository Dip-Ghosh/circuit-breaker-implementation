<script setup>
import { reactive, ref } from 'vue';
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

const form = reactive({ name: '', email: '', phone: '', password: '', password_confirmation: '' });
const errors = ref({});
const error = ref('');
const loading = ref(false);

const submit = async () => {
    errors.value = {};
    error.value = '';
    loading.value = true;
    try {
        const data = await auth.register({ ...form, phone: form.phone || null });
        if (data.cart) cart.setCart(data.cart);
        else await cart.fetchCart();
        ui.toast('Your account is ready. Use WELCOME10 for 10% off your first order.', 'success', 6000);
        router.replace(route.query.redirect || { name: 'store.home' });
    } catch (e) {
        errors.value = e.response?.data?.errors ?? {};
        if (!Object.keys(errors.value).length) error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
};
</script>

<template>
    <AuthCard title="Create your account" subtitle="It takes less than a minute.">
        <form class="space-y-4" @submit.prevent="submit">
            <div v-for="field in [
                { name: 'name', label: 'Full name', type: 'text', auto: 'name' },
                { name: 'email', label: 'Email', type: 'email', auto: 'email' },
                { name: 'phone', label: 'Mobile number (optional)', type: 'tel', auto: 'tel' },
                { name: 'password', label: 'Password (at least 8 characters)', type: 'password', auto: 'new-password' },
                { name: 'password_confirmation', label: 'Confirm password', type: 'password', auto: 'new-password' },
            ]" :key="field.name">
                <label :for="`reg-${field.name}`" class="mb-1 block text-sm font-medium">{{ field.label }}</label>
                <input :id="`reg-${field.name}`" v-model="form[field.name]" :type="field.type" class="field" :autocomplete="field.auto"
                       :data-testid="`register-${field.name}`">
                <p v-if="errors[field.name]" class="mt-1 text-xs text-sale">{{ errors[field.name][0] }}</p>
            </div>
            <p v-if="error" class="rounded-lg bg-pink-50 p-3 text-sm text-sale" role="alert">{{ error }}</p>
            <button type="submit" class="btn btn-primary w-full" :disabled="loading" data-testid="register-submit">
                {{ loading ? 'Creating your account…' : 'Create account' }}
            </button>
        </form>
        <p class="mt-5 text-center text-sm text-slate-600">
            Already have an account?
            <router-link :to="{ name: 'store.login', query: route.query }" class="font-semibold text-brand-700 hover:underline">Sign in</router-link>
        </p>
    </AuthCard>
</template>
