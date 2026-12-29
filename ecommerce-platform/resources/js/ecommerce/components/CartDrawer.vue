<script setup>
import { useRouter } from 'vue-router';
import { useCartStore } from '../stores/cart';
import { useUiStore } from '../stores/ui';
import CartLine from './CartLine.vue';
import FreeDeliveryBar from './FreeDeliveryBar.vue';
import AppIcon from './AppIcon.vue';
import { money } from '../lib/format';

const cart = useCartStore();
const ui = useUiStore();
const router = useRouter();

const go = (name) => {
    ui.closeAll();
    router.push({ name });
};
</script>

<template>
    <Teleport to="body">
        <Transition enter-from-class="opacity-0" leave-to-class="opacity-0" enter-active-class="transition" leave-active-class="transition">
            <div v-if="ui.cartOpen" class="fixed inset-0 z-50 bg-ink/40" @click="ui.closeAll()" />
        </Transition>
        <Transition enter-from-class="translate-x-full" leave-to-class="translate-x-full"
                    enter-active-class="transition duration-200" leave-active-class="transition duration-200">
            <aside v-if="ui.cartOpen" class="fixed inset-y-0 right-0 z-50 flex w-full max-w-md flex-col bg-white shadow-2xl"
                   role="dialog" aria-modal="true" aria-label="Your cart" data-testid="cart-drawer"
                   @keydown.esc="ui.closeAll()">
                <header class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
                    <h2 class="text-lg font-bold text-ink">Your cart <span class="text-slate-400">({{ cart.itemCount }})</span></h2>
                    <button type="button" class="rounded-lg p-2 hover:bg-slate-100" aria-label="Close cart" @click="ui.closeAll()">
                        <AppIcon name="close" class="h-5 w-5" />
                    </button>
                </header>

                <div v-if="cart.isEmpty" class="flex flex-1 flex-col items-center justify-center gap-3 p-8 text-center">
                    <div class="rounded-full bg-brand-50 p-5 text-brand-600"><AppIcon name="basket" class="h-10 w-10" /></div>
                    <p class="font-semibold text-ink">Your cart is empty</p>
                    <p class="text-sm text-slate-500">Fresh groceries are a few taps away.</p>
                    <button type="button" class="btn btn-primary mt-2" @click="go('store.home')">Start shopping</button>
                </div>

                <template v-else>
                    <div class="flex-1 overflow-y-auto px-5">
                        <FreeDeliveryBar class="mt-4" />
                        <ul class="divide-y divide-slate-100">
                            <CartLine v-for="line in cart.lines" :key="line.product_variant_id" :line="line" compact />
                        </ul>
                    </div>
                    <footer class="border-t border-slate-100 p-5">
                        <div class="flex justify-between text-sm text-slate-600">
                            <span>Subtotal</span><span>{{ money(cart.pricing.subtotal) }}</span>
                        </div>
                        <div v-if="cart.pricing.discount_total > 0" class="flex justify-between text-sm text-brand-700">
                            <span>Discount</span><span>−{{ money(cart.pricing.discount_total) }}</span>
                        </div>
                        <div class="mt-1 flex justify-between text-base font-bold text-ink">
                            <span>Total</span><span data-testid="drawer-total">{{ money(cart.pricing.grand_total) }}</span>
                        </div>
                        <p class="text-xs text-slate-500">Includes VAT and delivery.</p>
                        <div class="mt-4 grid grid-cols-2 gap-2">
                            <button type="button" class="btn btn-ghost" @click="go('store.cart')">View cart</button>
                            <button type="button" class="btn btn-primary" data-testid="drawer-checkout" @click="go('store.checkout')">Checkout</button>
                        </div>
                    </footer>
                </template>
            </aside>
        </Transition>
    </Teleport>
</template>
