<script setup>
import { computed, onMounted, ref } from 'vue';
import api from '../api';
import { date, money } from '../lib/format';

const dashboard = ref(null);
const days = ref(30);
const error = ref('');
const loading = ref(false);
const hovered = ref(null);

const fetchDashboard = async () => {
    loading.value = true;
    error.value = '';
    try {
        const { data } = await api.get('/admin/analytics/dashboard', { params: { days: days.value } });
        dashboard.value = data;
    } catch (e) {
        error.value = e.response?.status === 403
            ? 'Your account does not have access to analytics.'
            : (e.response?.data?.message || 'Analytics are unavailable right now. Please try again.');
    } finally {
        loading.value = false;
    }
};

onMounted(fetchDashboard);

const kpis = computed(() => {
    const k = dashboard.value?.kpis;
    if (!k) return [];
    return [
        { label: 'Net revenue', value: money(k.net_revenue), tone: 'text-emerald-400' },
        { label: 'Orders', value: k.total_orders.toLocaleString('en-GB'), tone: 'text-white' },
        { label: 'Average order value', value: money(k.average_order_value), tone: 'text-white' },
        { label: 'Units sold', value: k.units_sold.toLocaleString('en-GB'), tone: 'text-white' },
        { label: 'Cart conversion', value: `${k.conversion_rate}%`, tone: 'text-indigo-300' },
        { label: 'Discounts given', value: money(k.total_discounts), tone: 'text-white' },
        { label: 'Refunds', value: money(k.total_refunds), tone: 'text-white' },
        { label: 'Abandoned carts', value: k.abandoned_carts.toLocaleString('en-GB'), hint: money(k.abandoned_value), tone: 'text-amber-300' },
    ];
});

const hasSales = computed(() => (dashboard.value?.kpis?.total_orders ?? 0) > 0);

/* Daily revenue: one bar per day with sales, scaled to the busiest day. */
const daily = computed(() => (dashboard.value?.daily_revenue ?? []).map((d) => ({
    date: d.date,
    orders: Number(d.orders),
    revenue: Number(d.revenue),
})));
const maxRevenue = computed(() => Math.max(1, ...daily.value.map((d) => d.revenue)));
</script>

<template>
    <div class="space-y-8">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold text-white">Sales analytics</h1>
                <p class="text-sm text-slate-400">
                    From the <code class="text-indigo-300">analytics_dw</code> warehouse, so reports never slow down the shop.
                </p>
            </div>
            <div class="flex items-center gap-2">
                <label for="period" class="sr-only">Period</label>
                <select id="period" v-model="days" class="rounded-lg border border-slate-700 bg-slate-800 px-3 py-2 text-sm text-white" @change="fetchDashboard">
                    <option :value="7">Last 7 days</option>
                    <option :value="30">Last 30 days</option>
                    <option :value="90">Last 90 days</option>
                    <option :value="365">Last 12 months</option>
                </select>
                <button type="button" class="rounded-lg bg-slate-800 px-3 py-2 text-sm hover:bg-slate-700 disabled:opacity-50" :disabled="loading" @click="fetchDashboard">
                    {{ loading ? 'Refreshing…' : 'Refresh' }}
                </button>
            </div>
        </div>

        <div v-if="error" class="rounded-xl border border-rose-800 bg-rose-950/60 p-4 text-sm text-rose-200" role="alert">{{ error }}</div>

        <div v-else-if="loading && !dashboard" class="text-sm text-slate-400">Loading figures…</div>

        <template v-else-if="dashboard">
            <div v-if="!hasSales" class="rounded-xl border border-slate-800 bg-slate-950 p-5 text-sm text-slate-300" data-testid="analytics-empty">
                <p class="font-semibold text-white">No confirmed sales in this period yet.</p>
                <p class="mt-1 text-slate-400">
                    Orders appear here once they are confirmed: straight away for cash on delivery, and after payment for online orders.
                    To load orders placed earlier, run <code class="text-indigo-300">make artisan c="ecommerce:analytics-backfill"</code>.
                </p>
            </div>

            <dl class="grid grid-cols-2 gap-4 xl:grid-cols-4">
                <div v-for="kpi in kpis" :key="kpi.label" class="rounded-xl border border-slate-800 bg-slate-950 p-5">
                    <dt class="text-xs uppercase tracking-wider text-slate-400">{{ kpi.label }}</dt>
                    <dd class="mt-1 text-2xl font-semibold" :class="kpi.tone">
                        {{ kpi.value }}
                        <span v-if="kpi.hint" class="text-xs font-normal text-slate-400">({{ kpi.hint }})</span>
                    </dd>
                </div>
            </dl>

            <section class="rounded-xl border border-slate-800 bg-slate-950 p-6" aria-labelledby="daily-heading">
                <h2 id="daily-heading" class="text-lg font-semibold">Revenue by day</h2>
                <p v-if="!daily.length" class="py-10 text-center text-sm text-slate-500">No sales to chart yet.</p>
                <template v-else>
                    <div class="relative mt-4">
                        <div class="flex h-48 items-end gap-0.5 border-b border-slate-700" role="img" :aria-label="`Revenue by day for the last ${dashboard.period_days} days. The table below has the figures.`">
                            <div v-for="d in daily" :key="d.date" class="group flex h-full min-w-0 flex-1 items-end justify-center"
                                 @mouseenter="hovered = d" @mouseleave="hovered = null" @focus="hovered = d" @blur="hovered = null" tabindex="0">
                                <div class="w-full max-w-6 rounded-t bg-indigo-400 transition-opacity group-hover:opacity-80"
                                     :style="{ height: `${Math.max(2, (d.revenue / maxRevenue) * 100)}%` }" />
                            </div>
                        </div>
                        <div v-if="hovered" class="pointer-events-none absolute right-0 top-0 rounded-lg border border-slate-700 bg-slate-900 px-3 py-2 text-xs shadow-lg" aria-live="polite">
                            <div class="font-semibold text-white">{{ date(hovered.date) }}</div>
                            <div class="text-slate-300">{{ money(hovered.revenue) }} · {{ hovered.orders }} order{{ hovered.orders === 1 ? '' : 's' }}</div>
                        </div>
                        <div class="mt-1 flex justify-between text-xs text-slate-500">
                            <span>{{ date(daily[0].date) }}</span>
                            <span>Highest day: {{ money(maxRevenue) }}</span>
                            <span>{{ date(daily[daily.length - 1].date) }}</span>
                        </div>
                    </div>
                    <details class="mt-4 text-sm">
                        <summary class="cursor-pointer text-slate-400 hover:text-slate-200">Show as a table</summary>
                        <table class="mt-2 w-full">
                            <thead class="border-b border-slate-800 text-left text-slate-400">
                                <tr><th class="pb-2">Day</th><th class="pb-2">Orders</th><th class="pb-2 text-right">Revenue</th></tr>
                            </thead>
                            <tbody class="divide-y divide-slate-800/70">
                                <tr v-for="d in daily" :key="d.date">
                                    <td class="py-1.5">{{ date(d.date) }}</td><td class="py-1.5">{{ d.orders }}</td><td class="py-1.5 text-right">{{ money(d.revenue) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </details>
                </template>
            </section>

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                <section class="rounded-xl border border-slate-800 bg-slate-950 p-6">
                    <h2 class="mb-4 text-lg font-semibold">Best-selling products</h2>
                    <table class="w-full text-sm">
                        <thead class="border-b border-slate-800 text-left text-slate-400">
                            <tr><th class="pb-2">Product</th><th class="pb-2">Units</th><th class="pb-2 text-right">Revenue</th></tr>
                        </thead>
                        <tbody class="divide-y divide-slate-800/70">
                            <tr v-for="sku in dashboard.top_skus" :key="sku.product_variant_id">
                                <td class="py-2.5">{{ sku.product_name }} <span class="block text-xs text-slate-500">{{ sku.sku }}</span></td>
                                <td class="py-2.5">{{ Number(sku.units_sold).toLocaleString('en-GB') }}</td>
                                <td class="py-2.5 text-right">{{ money(sku.revenue) }}</td>
                            </tr>
                            <tr v-if="!dashboard.top_skus.length">
                                <td colspan="3" class="py-6 text-center text-slate-500">No sales yet.</td>
                            </tr>
                        </tbody>
                    </table>
                </section>

                <section class="rounded-xl border border-slate-800 bg-slate-950 p-6">
                    <h2 class="mb-4 text-lg font-semibold">Warehouse performance</h2>
                    <table class="w-full text-sm">
                        <thead class="border-b border-slate-800 text-left text-slate-400">
                            <tr><th class="pb-2">Hub</th><th class="pb-2">Orders</th><th class="pb-2">Units</th><th class="pb-2 text-right">Revenue</th></tr>
                        </thead>
                        <tbody class="divide-y divide-slate-800/70">
                            <tr v-for="wh in dashboard.warehouse_performance" :key="wh.warehouse_id ?? 'none'">
                                <td class="py-2.5">{{ wh.name }} <span class="block text-xs text-slate-500">{{ wh.city }}</span></td>
                                <td class="py-2.5">{{ wh.orders }}</td>
                                <td class="py-2.5">{{ Number(wh.units_shipped).toLocaleString('en-GB') }}</td>
                                <td class="py-2.5 text-right">{{ money(wh.revenue) }}</td>
                            </tr>
                            <tr v-if="!dashboard.warehouse_performance.length">
                                <td colspan="4" class="py-6 text-center text-slate-500">No shipments yet.</td>
                            </tr>
                        </tbody>
                    </table>
                </section>
            </div>
        </template>
    </div>
</template>
