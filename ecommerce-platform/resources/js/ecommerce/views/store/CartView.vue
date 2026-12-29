<script setup>
import { ref } from 'vue';
import { useCartStore } from '../../stores/cart';
import CartLine from '../../components/CartLine.vue';
import FreeDeliveryBar from '../../components/FreeDeliveryBar.vue';
import OrderSummary from '../../components/OrderSummary.vue';
import AppIcon from '../../components/AppIcon.vue';

const cart = useCartStore();
const coupon = ref(cart.cart?.coupon_code ?? '');
const applying = ref(false);

const apply = async () => {
    applying.value = true;
    await cart.applyCoupon(coupon.value.trim());
    applying.value = false;
};
const removeCoupon = async () => {
    coupon.value = '';
    await cart.applyCoupon('');
};
</script>

<template>
    <div>
        <h1 class="text-2xl font-extrabold">Your cart</h1>

        <div v-if="cart.loaded && cart.isEmpty" class="card mt-5 p-10 text-center" data-testid="empty-cart">
            <div class="mx-auto w-fit rounded-full bg-brand-50 p-5 text-brand-600"><AppIcon name="basket" class="h-10 w-10" /></div>
            <p class="mt-3 font-semibold">Your cart is empty</p>
            <router-link :to="{ name: 'store.home' }" class="btn btn-primary mt-4">Start shopping</router-link>
        </div>

        <div v-else class="mt-5 grid gap-6 lg:grid-cols-[1fr_22rem]">
            <section class="card p-5">
                <FreeDeliveryBar />
                <ul class="mt-2 divide-y divide-slate-100">
                    <CartLine v-for="line in cart.lines" :key="line.product_variant_id" :line="line" />
                </ul>
            </section>

            <aside class="space-y-4">
                <div class="card p-5">
                    <h2 class="mb-3 text-sm font-bold">Coupon</h2>
                    <div v-if="cart.pricing.coupon" class="flex items-center justify-between rounded-lg bg-brand-50 px-3 py-2 text-sm">
                        <span class="flex items-center gap-2 font-semibold text-brand-800"><AppIcon name="tag" class="h-4 w-4" />{{ cart.pricing.coupon.code }}</span>
                        <button type="button" class="text-xs text-slate-500 hover:text-sale" @click="removeCoupon">Remove</button>
                    </div>
                    <form v-else class="flex gap-2" @submit.prevent="apply">
                        <label for="coupon" class="sr-only">Coupon code</label>
                        <input id="coupon" v-model="coupon" class="field uppercase" placeholder="e.g. SAVE100" data-testid="coupon-input">
                        <button type="submit" class="btn btn-ghost" :disabled="!coupon.trim() || applying">Apply</button>
                    </form>
                    <p v-if="cart.pricing.coupon_error" class="mt-2 text-xs text-sale">{{ cart.pricing.coupon_error }}</p>
                </div>

                <div class="card p-5">
                    <OrderSummary :pricing="cart.pricing" />
                    <router-link :to="{ name: 'store.checkout' }" class="btn btn-primary mt-5 w-full" data-testid="go-to-checkout">
                        Proceed to checkout
                    </router-link>
                </div>
            </aside>
        </div>
    </div>
</template>
