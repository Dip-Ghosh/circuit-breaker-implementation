<script setup>
import { onMounted, ref } from 'vue';
import api from '../../api';
import StatusBadge from '../../components/StatusBadge.vue';
import AppIcon from '../../components/AppIcon.vue';
import { date, money } from '../../lib/format';

const orders = ref(null);
const failed = ref(false);

onMounted(async () => {
    try {
        orders.value = (await api.get('/orders')).data.data;
    } catch {
        failed.value = true;
    }
});
</script>

<template>
    <div class="mx-auto max-w-3xl">
        <h1 class="text-2xl font-extrabold">Your orders</h1>

        <p v-if="failed" class="card mt-5 p-6 text-center">We couldn't load your orders. Please refresh the page.</p>
        <div v-else-if="orders && !orders.length" class="card mt-5 p-10 text-center">
            <p class="font-semibold">No orders yet</p>
            <router-link :to="{ name: 'store.home' }" class="btn btn-primary mt-4">Start shopping</router-link>
        </div>
        <ul v-else-if="orders" class="mt-5 space-y-3">
            <li v-for="order in orders" :key="order.id">
                <router-link :to="{ name: 'store.order', params: { orderNumber: order.order_number } }"
                             class="card flex items-center justify-between gap-4 p-4 transition hover:shadow-md" data-testid="order-row">
                    <div>
                        <p class="font-semibold">{{ order.order_number }}</p>
                        <p class="text-sm text-slate-500">{{ date(order.created_at) }} · {{ order.items_count ?? order.items?.length ?? '' }} items</p>
                    </div>
                    <div class="flex items-center gap-4">
                        <StatusBadge :status="order.status" />
                        <span class="font-bold">{{ money(order.grand_total) }}</span>
                        <AppIcon name="chevron" class="h-4 w-4 text-slate-400" />
                    </div>
                </router-link>
            </li>
        </ul>
        <div v-else class="mt-5 space-y-3" aria-hidden="true">
            <div v-for="n in 3" :key="n" class="card h-20 animate-pulse bg-slate-100" />
        </div>
    </div>
</template>
