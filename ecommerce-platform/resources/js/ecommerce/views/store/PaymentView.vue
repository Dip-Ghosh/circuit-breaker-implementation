<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api from '../../api';
import AppIcon from '../../components/AppIcon.vue';
import { useUiStore } from '../../stores/ui';
import { errorMessage, money } from '../../lib/format';
import { PAYMENT_LABELS } from '../../lib/payment';

const route = useRoute();
const router = useRouter();
const ui = useUiStore();

const session = ref(null);
const loadError = ref('');
const submitting = ref('');

onMounted(async () => {
    try {
        session.value = (await api.get(`/payments/sandbox/${encodeURIComponent(route.params.reference)}`)).data.data;
    } catch (error) {
        loadError.value = errorMessage(error, 'We could not find this payment.');
    }
});

const payable = computed(() => session.value?.status === 'PENDING' && session.value?.order_status === 'PENDING');

const complete = async (outcome) => {
    submitting.value = outcome;
    try {
        const { data } = await api.post(`/payments/sandbox/${encodeURIComponent(route.params.reference)}`, { outcome });
        router.replace({ name: 'store.order', params: { orderNumber: data.order_number ?? session.value.order_number }, query: { payment: outcome } });
    } catch (error) {
        ui.toast(errorMessage(error, 'We could not complete the payment. Please try again.'), 'error', 6000);
        submitting.value = '';
    }
};
</script>

<template>
    <div class="mx-auto max-w-md">
        <p v-if="loadError" class="card p-8 text-center" data-testid="payment-error">{{ loadError }}</p>

        <section v-else-if="session" class="card overflow-hidden" aria-labelledby="pay-heading">
            <div class="bg-amber-50 px-5 py-3 text-xs font-medium text-amber-800" role="note">
                Test payment page: no money is taken. A live shop sends you to {{ PAYMENT_LABELS[session.provider] ?? session.provider }} here.
            </div>

            <div class="p-6">
                <h1 id="pay-heading" class="flex items-center gap-2 text-xl font-extrabold">
                    <AppIcon name="shield" class="h-5 w-5 text-brand-600" /> Pay with {{ PAYMENT_LABELS[session.provider] ?? session.provider }}
                </h1>
                <p class="mt-1 text-sm text-slate-500">Order {{ session.order_number }}</p>

                <p class="mt-6 text-sm text-slate-500">Amount to pay</p>
                <p class="text-3xl font-extrabold" data-testid="payment-amount">{{ money(session.amount, session.currency) }}</p>

                <template v-if="payable">
                    <button type="button" class="btn btn-primary mt-6 w-full" :disabled="!!submitting" data-testid="approve-payment" @click="complete('approved')">
                        {{ submitting === 'approved' ? 'Paying…' : `Pay ${money(session.amount, session.currency)}` }}
                    </button>
                    <button type="button" class="btn btn-ghost mt-2 w-full" :disabled="!!submitting" data-testid="decline-payment" @click="complete('declined')">
                        {{ submitting === 'declined' ? 'Cancelling…' : 'Cancel payment' }}
                    </button>
                    <p class="mt-3 text-center text-xs text-slate-500">
                        Cancelling releases the items and closes the order.
                    </p>
                </template>
                <template v-else>
                    <p class="mt-6 rounded-xl bg-slate-50 p-3 text-sm text-slate-600">This payment has already been completed.</p>
                    <router-link :to="{ name: 'store.order', params: { orderNumber: session.order_number } }" class="btn btn-primary mt-4 w-full">View your order</router-link>
                </template>
            </div>
        </section>

        <div v-else class="card h-72 animate-pulse bg-slate-100" aria-hidden="true" />
    </div>
</template>
