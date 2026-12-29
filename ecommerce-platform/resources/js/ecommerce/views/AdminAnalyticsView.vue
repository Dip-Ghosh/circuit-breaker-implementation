<script setup>
import { onMounted, ref } from 'vue';
import api from '../api';

const dashboard = ref(null);
const days = ref(30);
const error = ref('');
const loading = ref(false);

const fetchDashboard = async () => {
    loading.value = true;
    error.value = '';
    try {
        const { data } = await api.get('/admin/analytics/dashboard', {
            params: { days: days.value },
        });
        dashboard.value = data;
    } catch (e) {
        error.value = e.response?.data?.message || 'Access denied or analytics unavailable.';
    } finally {
        loading.value = false;
    }
};

onMounted(fetchDashboard);
</script>

<template>
    <div class="space-y-8">
        <div class="flex items-center justify-between">
            <div>
                <h1 class="text-2xl font-semibold text-white">Executive Analytics Dashboard</h1>
                <p class="text-sm text-slate-400">
                    Sourced exclusively from <code class="text-indigo-400">analytics_dw</code> (zero load on <code class="text-slate-300">core_db</code>)
                </p>
            </div>
            <select v-model="days" @change="fetchDashboard" class="bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white">
                <option :value="7">Last 7 days</option>
                <option :value="30">Last 30 days</option>
                <option :value="90">Last 90 days</option>
            </select>
        </div>

        <div v-if="error" class="p-4 rounded-xl bg-rose-950/60 border border-rose-800 text-rose-200 text-sm">
            {{ error }}
        </div>

        <div v-else-if="loading" class="text-slate-400 text-sm">Loading star-schema metrics...</div>

        <template v-else-if="dashboard">
            <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
                <div class="bg-slate-950 border border-slate-800 rounded-xl p-5">
                    <div class="text-xs text-slate-400 uppercase tracking-wider">Net Revenue</div>
                    <div class="text-2xl font-semibold text-emerald-400 mt-1">
                        BDT {{ Number(dashboard.kpis.net_revenue).toLocaleString() }}
                    </div>
                </div>
                <div class="bg-slate-950 border border-slate-800 rounded-xl p-5">
                    <div class="text-xs text-slate-400 uppercase tracking-wider">Total Orders</div>
                    <div class="text-2xl font-semibold text-white mt-1">{{ dashboard.kpis.total_orders }}</div>
                </div>
                <div class="bg-slate-950 border border-slate-800 rounded-xl p-5">
                    <div class="text-xs text-slate-400 uppercase tracking-wider">Conversion Rate</div>
                    <div class="text-2xl font-semibold text-indigo-400 mt-1">{{ dashboard.kpis.conversion_rate }}%</div>
                </div>
                <div class="bg-slate-950 border border-slate-800 rounded-xl p-5">
                    <div class="text-xs text-slate-400 uppercase tracking-wider">Abandoned Carts</div>
                    <div class="text-2xl font-semibold text-amber-400 mt-1">
                        {{ dashboard.kpis.abandoned_carts }}
                        <span class="text-xs text-slate-400 font-normal">(BDT {{ dashboard.kpis.abandoned_value }})</span>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <section class="bg-slate-950 border border-slate-800 rounded-xl p-6">
                    <h2 class="text-lg font-semibold mb-4">Top SKUs</h2>
                    <table class="w-full text-sm">
                        <thead class="text-slate-400 border-b border-slate-800 text-left">
                            <tr>
                                <th class="pb-2">SKU</th>
                                <th class="pb-2">Units</th>
                                <th class="pb-2 text-right">Revenue</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-800/70">
                            <tr v-for="sku in dashboard.top_skus" :key="sku.product_variant_id">
                                <td class="py-2.5">{{ sku.sku }} — {{ sku.product_name }}</td>
                                <td class="py-2.5">{{ sku.units_sold }}</td>
                                <td class="py-2.5 text-right">BDT {{ Number(sku.revenue).toLocaleString() }}</td>
                            </tr>
                            <tr v-if="!dashboard.top_skus.length">
                                <td colspan="3" class="py-6 text-center text-slate-500">No ETL sales facts loaded yet.</td>
                            </tr>
                        </tbody>
                    </table>
                </section>

                <section class="bg-slate-950 border border-slate-800 rounded-xl p-6">
                    <h2 class="text-lg font-semibold mb-4">Warehouse Performance</h2>
                    <table class="w-full text-sm">
                        <thead class="text-slate-400 border-b border-slate-800 text-left">
                            <tr>
                                <th class="pb-2">Hub</th>
                                <th class="pb-2">Orders</th>
                                <th class="pb-2 text-right">Revenue</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-800/70">
                            <tr v-for="wh in dashboard.warehouse_performance" :key="wh.warehouse_id">
                                <td class="py-2.5">{{ wh.name }} ({{ wh.city }})</td>
                                <td class="py-2.5">{{ wh.orders }}</td>
                                <td class="py-2.5 text-right">BDT {{ Number(wh.revenue).toLocaleString() }}</td>
                            </tr>
                            <tr v-if="!dashboard.warehouse_performance.length">
                                <td colspan="3" class="py-6 text-center text-slate-500">No warehouse facts loaded yet.</td>
                            </tr>
                        </tbody>
                    </table>
                </section>
            </div>
        </template>
    </div>
</template>
