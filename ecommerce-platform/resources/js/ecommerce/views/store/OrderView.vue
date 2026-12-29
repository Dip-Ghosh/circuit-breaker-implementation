<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api from '../../api';
import StatusBadge from '../../components/StatusBadge.vue';
import OrderSummary from '../../components/OrderSummary.vue';
import AppIcon from '../../components/AppIcon.vue';
import { useUiStore } from '../../stores/ui';
import { date, errorMessage, money } from '../../lib/format';
import { PAYMENT_LABELS, goToPayment } from '../../lib/payment';

const route = useRoute();
const router = useRouter();
const ui = useUiStore();
const order = ref(null);
const notFound = ref(false);
const startingPayment = ref(false);
const justPlaced = computed(() => route.query.placed === '1');
const paymentOutcome = computed(() => route.query.payment);

const payment = computed(() => order.value?.payments?.at(-1) ?? null);
const PAYMENT_STATUS = {
    PENDING: 'Waiting for payment',
    AUTHORIZED: 'Pay on delivery',
    CAPTURED: 'Paid',
    FAILED: 'Payment failed',
    PARTIALLY_REFUNDED: 'Partly refunded',
    REFUNDED: 'Refunded',
};
const awaitingPayment = computed(() => order.value?.status === 'PENDING'
    && order.value?.payment_method !== 'cod'
    && payment.value?.status === 'PENDING');

/* One banner at most, so the page keeps a single h1. */
const banner = computed(() => {
    if (!order.value) return null;
    if (order.value.status === 'FAILED' || paymentOutcome.value === 'declined') return 'declined';
    if (awaitingPayment.value) return 'pending';
    if (paymentOutcome.value === 'approved') return 'approved';
    if (justPlaced.value) return 'placed';
    return null;
});

const payNow = async () => {
    startingPayment.value = true;
    try {
        const { data } = await api.post(`/orders/${encodeURIComponent(order.value.order_number)}/payment`);
        await goToPayment(router, data.redirect_url);
    } catch (error) {
        ui.toast(errorMessage(error, 'We could not start the payment. Please try again.'), 'error', 6000);
        startingPayment.value = false;
    }
};

onMounted(async () => {
    try {
        order.value = (await api.get(`/orders/${route.params.orderNumber}`)).data.data;
    } catch {
        notFound.value = true;
    }
});

const pricing = computed(() => order.value && ({
    subtotal: Number(order.value.subtotal),
    discount_total: Number(order.value.discount_total),
    tax_total: Number(order.value.tax_total),
    shipping_total: Number(order.value.shipping_total),
    grand_total: Number(order.value.grand_total),
    coupon: order.value.coupon_code ? { code: order.value.coupon_code } : null,
}));
</script>

<template>
    <div class="mx-auto max-w-4xl">
        <p v-if="notFound" class="card p-8 text-center">We couldn't find that order.</p>

        <template v-else-if="order">
            <section v-if="banner === 'placed'" class="mb-6 flex items-center gap-4 rounded-2xl bg-brand-600 p-5 text-white" data-testid="order-placed">
                <span class="rounded-full bg-white/20 p-3"><AppIcon name="check" class="h-7 w-7" :stroke="2.5" /></span>
                <div>
                    <h1 class="text-xl font-extrabold">Thank you, your order is in!</h1>
                    <p class="text-sm text-brand-100">
                        {{ order.payment_method === 'cod' ? 'Please keep the cash ready when it arrives.' : 'We will confirm it as soon as your payment clears.' }}
                    </p>
                </div>
            </section>

            <section v-else-if="banner === 'approved'" class="mb-6 flex items-center gap-4 rounded-2xl bg-brand-600 p-5 text-white" data-testid="payment-approved">
                <span class="rounded-full bg-white/20 p-3"><AppIcon name="check" class="h-7 w-7" :stroke="2.5" /></span>
                <div>
                    <h1 class="text-xl font-extrabold">Payment received, thank you!</h1>
                    <p class="text-sm text-brand-100">Your order is confirmed and we are getting it ready.</p>
                </div>
            </section>
            <section v-else-if="banner === 'declined'" class="mb-6 rounded-2xl bg-pink-50 p-5 text-sm text-slate-700 ring-1 ring-pink-200" data-testid="payment-declined">
                <h1 class="text-lg font-extrabold text-sale">The payment did not go through</h1>
                <p class="mt-1">No money was taken and the items have been released. You are welcome to place a new order at any time.</p>
            </section>
            <section v-else-if="banner === 'pending'" class="mb-6 flex flex-wrap items-center justify-between gap-4 rounded-2xl bg-accent-100 p-5" data-testid="payment-pending">
                <div>
                    <h1 class="text-lg font-extrabold">Your order is waiting for payment</h1>
                    <p class="text-sm text-slate-600">Please pay soon: unpaid orders are cancelled after a short while and the items released.</p>
                </div>
                <button type="button" class="btn btn-primary" :disabled="startingPayment" data-testid="pay-now" @click="payNow">
                    {{ startingPayment ? 'Opening payment…' : `Pay now · ${money(order.grand_total)}` }}
                </button>
            </section>

            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <component :is="banner ? 'h2' : 'h1'" class="text-2xl font-extrabold" data-testid="order-number">{{ order.order_number }}</component>
                    <p class="text-sm text-slate-500">Placed on {{ date(order.created_at) }}</p>
                </div>
                <StatusBadge :status="order.status" />
            </div>

            <div class="mt-5 grid gap-6 lg:grid-cols-[1fr_20rem]">
                <section class="card p-5">
                    <h2 class="mb-2 font-bold">Items</h2>
                    <ul class="divide-y divide-slate-100 text-sm">
                        <li v-for="item in order.items" :key="item.id" class="flex justify-between gap-3 py-2.5">
                            <span><span class="font-semibold">{{ item.quantity }}×</span> {{ item.product_name }}
                                <span class="block text-xs text-slate-500">{{ money(item.unit_price) }} each</span></span>
                            <span class="font-semibold">{{ money(item.line_subtotal) }}</span>
                        </li>
                    </ul>
                    <div v-if="order.shipments?.length > 1" class="mt-4 rounded-xl bg-slate-50 p-3 text-xs text-slate-600">
                        Sent in {{ order.shipments.length }} parcels from
                        {{ order.shipments.map((s) => s.warehouse?.name).filter(Boolean).join(' and ') }}.
                    </div>
                </section>

                <aside class="space-y-4">
                    <div class="card p-5"><OrderSummary :pricing="pricing" /></div>
                    <div class="card space-y-3 p-5 text-sm">
                        <div>
                            <h3 class="font-bold">Delivering to</h3>
                            <p class="text-slate-600">{{ order.shipping_address.recipient_name }}<br>{{ order.shipping_address.address_line }}<br>{{ order.shipping_address.city }} · {{ order.shipping_address.phone }}</p>
                        </div>
                        <div>
                            <h3 class="font-bold">Payment</h3>
                            <p class="text-slate-600">{{ PAYMENT_LABELS[order.payment_method] ?? order.payment_method }}</p>
                            <p v-if="payment" class="text-xs text-slate-500" data-testid="payment-status">{{ PAYMENT_STATUS[payment.status] ?? payment.status }}</p>
                        </div>
                    </div>
                    <router-link :to="{ name: 'store.home' }" class="btn btn-ghost w-full">Continue shopping</router-link>
                </aside>
            </div>
        </template>

        <div v-else class="card h-64 animate-pulse bg-slate-100" aria-hidden="true" />
    </div>
</template>
