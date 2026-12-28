<script setup>
import { onMounted, ref } from 'vue';
import { useCartStore } from '../stores/cart';
import { useAuthStore } from '../stores/auth';
import api from '../api';
import { useRouter } from 'vue-router';

const cart = useCartStore();
const auth = useAuthStore();
const router = useRouter();
const couponInput = ref('');
const statusMsg = ref('');

onMounted(() => cart.fetchCart());

const applyCoupon = async () => {
    statusMsg.value = '';
    try {
        await cart.applyCoupon(couponInput.value);
        statusMsg.value = cart.pricing.coupon_error || 'Coupon applied.';
    } catch (e) {
        statusMsg.value = e.response?.data?.message || 'Could not apply coupon.';
    }
};

const checkoutCod = async () => {
    if (!auth.isAuthenticated) {
        router.push('/store/login');
        return;
    }

    try {
        const idempotencyKey = crypto.randomUUID();
        const { data } = await api.post(
            '/checkout',
            {
                payment_method: 'cod',
                shipping_address: {
                    recipient_name: auth.user?.name || 'Customer',
                    phone: auth.user?.phone || '+8801700000000',
                    address_line: 'House 12, Road 5, Dhanmondi',
                    city: 'Dhaka',
                    postal_code: '1209',
                },
            },
            { headers: { 'Idempotency-Key': idempotencyKey } },
        );
        statusMsg.value = `Order ${data.order.order_number} confirmed!`;
        await cart.fetchCart();
    } catch (e) {
        statusMsg.value = e.response?.data?.message || 'Checkout failed.';
    }
};
</script>

<template>
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="lg:col-span-2 bg-white rounded-xl border border-slate-200 p-6">
            <h1 class="text-xl font-semibold mb-4">Shopping Cart</h1>
            <p v-if="!cart.items.length" class="text-slate-500 text-sm">Your cart is empty.</p>

            <div v-else class="divide-y divide-slate-100">
                <div v-for="item in cart.items" :key="item.product_variant_id" class="py-4 flex items-center justify-between gap-4">
                    <div>
                        <div class="font-medium text-slate-900">{{ item.product_name }}</div>
                        <div class="text-xs text-slate-500">{{ item.sku }} · {{ item.title }}</div>
                        <div class="text-sm text-slate-700 mt-0.5">BDT {{ item.unit_price }} × {{ item.quantity }}</div>
                    </div>
                    <div class="flex items-center gap-2">
                        <button @click="cart.updateItem(item.product_variant_id, item.quantity - 1)" class="w-8 h-8 rounded border">-</button>
                        <span class="w-6 text-center text-sm">{{ item.quantity }}</span>
                        <button @click="cart.updateItem(item.product_variant_id, item.quantity + 1)" class="w-8 h-8 rounded border">+</button>
                    </div>
                </div>
            </div>
        </div>

        <aside class="bg-white rounded-xl border border-slate-200 p-6 h-fit space-y-4">
            <h2 class="text-lg font-semibold">Order Summary</h2>
            <div class="text-sm space-y-1.5 text-slate-700">
                <div class="flex justify-between"><span>Subtotal</span><span>BDT {{ cart.pricing.subtotal }}</span></div>
                <div class="flex justify-between text-emerald-700"><span>Discount</span><span>-BDT {{ cart.pricing.discount_total }}</span></div>
                <div class="flex justify-between"><span>Tax</span><span>BDT {{ cart.pricing.tax_total }}</span></div>
                <div class="flex justify-between"><span>Shipping</span><span>BDT {{ cart.pricing.shipping_total }}</span></div>
                <div class="flex justify-between font-semibold text-base pt-2 border-t text-slate-900">
                    <span>Grand Total</span><span>BDT {{ cart.pricing.grand_total }}</span>
                </div>
            </div>

            <form @submit.prevent="applyCoupon" class="flex gap-2">
                <input v-model="couponInput" placeholder="Coupon code" class="flex-1 px-3 py-1.5 border rounded-lg text-sm" />
                <button type="submit" class="px-3 py-1.5 rounded-lg bg-slate-800 text-white text-sm">Apply</button>
            </form>

            <button
                :disabled="!cart.items.length"
                @click="checkoutCod"
                class="w-full py-2.5 rounded-lg bg-indigo-600 text-white font-medium text-sm hover:bg-indigo-700 disabled:opacity-50"
            >
                Checkout (Idempotent COD)
            </button>

            <p v-if="statusMsg" class="text-xs text-indigo-700 bg-indigo-50 p-2.5 rounded-lg">{{ statusMsg }}</p>
        </aside>
    </div>
</template>
