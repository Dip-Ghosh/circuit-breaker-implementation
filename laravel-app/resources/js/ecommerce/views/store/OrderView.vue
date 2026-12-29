<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import api from '../../api';
import StatusBadge from '../../components/StatusBadge.vue';
import OrderSummary from '../../components/OrderSummary.vue';
import AppIcon from '../../components/AppIcon.vue';
import { date, money } from '../../lib/format';

const route = useRoute();
const order = ref(null);
const notFound = ref(false);
const justPlaced = computed(() => route.query.placed === '1');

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
const PAYMENT_LABELS = { cod: 'Cash on delivery', bkash: 'bKash', sslcommerz: 'SSLCommerz', stripe: 'Card' };
</script>

<template>
    <div class="mx-auto max-w-4xl">
        <p v-if="notFound" class="card p-8 text-center">We couldn't find that order.</p>

        <template v-else-if="order">
            <section v-if="justPlaced" class="mb-6 flex items-center gap-4 rounded-2xl bg-brand-600 p-5 text-white" data-testid="order-placed">
                <span class="rounded-full bg-white/20 p-3"><AppIcon name="check" class="h-7 w-7" :stroke="2.5" /></span>
                <div>
                    <h1 class="text-xl font-extrabold">Thank you, your order is in!</h1>
                    <p class="text-sm text-brand-100">
                        {{ order.payment_method === 'cod' ? 'Please keep the cash ready when it arrives.' : 'We will confirm it as soon as your payment clears.' }}
                    </p>
                </div>
            </section>

            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <component :is="justPlaced ? 'h2' : 'h1'" class="text-2xl font-extrabold" data-testid="order-number">{{ order.order_number }}</component>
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
                        </div>
                    </div>
                    <router-link :to="{ name: 'store.home' }" class="btn btn-ghost w-full">Continue shopping</router-link>
                </aside>
            </div>
        </template>

        <div v-else class="card h-64 animate-pulse bg-slate-100" aria-hidden="true" />
    </div>
</template>
