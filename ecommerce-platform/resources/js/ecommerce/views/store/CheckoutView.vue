<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import api from '../../api';
import { useAuthStore } from '../../stores/auth';
import { useCartStore } from '../../stores/cart';
import { useUiStore } from '../../stores/ui';
import OrderSummary from '../../components/OrderSummary.vue';
import AppIcon from '../../components/AppIcon.vue';
import { errorMessage, money } from '../../lib/format';
import { goToPayment } from '../../lib/payment';

const auth = useAuthStore();
const cart = useCartStore();
const ui = useUiStore();
const router = useRouter();

const PAYMENT_METHODS = [
    { value: 'cod', label: 'Cash on delivery', hint: 'Pay when your order arrives' },
    { value: 'bkash', label: 'bKash', hint: 'Mobile wallet' },
    { value: 'sslcommerz', label: 'SSLCommerz', hint: 'Cards, internet banking' },
    { value: 'stripe', label: 'Card', hint: 'Visa, Mastercard, Amex' },
];

const form = reactive({
    recipient_name: auth.user?.name ?? '',
    phone: auth.user?.phone ?? '',
    address_line: '',
    city: 'Dhaka',
    postal_code: '',
    notes: '',
    payment_method: 'cod',
});
const errors = ref({});
const placing = ref(false);

/*
 * One Idempotency-Key per version of the order. A retry of the same order
 * (double click, flaky network) reuses it, so the server places it once.
 * Changing the form is a different request, so it gets a new key.
 */
const newKey = () => (crypto.randomUUID ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(16).slice(2)}`);
let idempotencyKey = newKey();
watch(form, () => { idempotencyKey = newKey(); }, { deep: true });

const canPlace = computed(() => !cart.isEmpty && !placing.value);

const placeOrder = async () => {
    errors.value = {};
    placing.value = true;
    try {
        const { data } = await api.post('/checkout', {
            payment_method: form.payment_method,
            shipping_address: {
                recipient_name: form.recipient_name,
                phone: form.phone,
                address_line: form.address_line,
                city: form.city,
                postal_code: form.postal_code || null,
            },
            coupon_code: cart.cart?.coupon_code || null,
            notes: form.notes || null,
        }, { headers: { 'Idempotency-Key': idempotencyKey } });

        cart.reset();
        cart.fetchCart().catch(() => {});
        if (data.payment?.redirect_url) {
            await goToPayment(router, data.payment.redirect_url);
            return;
        }
        router.replace({ name: 'store.order', params: { orderNumber: data.order.order_number }, query: { placed: '1' } });
    } catch (error) {
        errors.value = error.response?.data?.errors ?? {};
        ui.toast(errorMessage(error, 'We could not place your order. Please try again.'), 'error', 6000);
    } finally {
        placing.value = false;
    }
};

const fieldError = (name) => errors.value[`shipping_address.${name}`]?.[0] ?? errors.value[name]?.[0];
</script>

<template>
    <div>
        <h1 class="text-2xl font-extrabold">Checkout</h1>

        <div v-if="cart.loaded && cart.isEmpty" class="card mt-5 p-10 text-center">
            <p class="font-semibold">Your cart is empty</p>
            <router-link :to="{ name: 'store.home' }" class="btn btn-primary mt-4">Start shopping</router-link>
        </div>

        <form v-else class="mt-5 grid gap-6 lg:grid-cols-[1fr_22rem]" novalidate @submit.prevent="placeOrder">
            <div class="space-y-6">
                <section class="card p-5" aria-labelledby="address-heading">
                    <h2 id="address-heading" class="mb-4 flex items-center gap-2 font-bold"><AppIcon name="truck" class="h-5 w-5 text-brand-600" /> Delivery address</h2>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label for="recipient" class="mb-1 block text-sm font-medium">Full name</label>
                            <input id="recipient" v-model="form.recipient_name" class="field" autocomplete="name" required data-testid="recipient">
                            <p v-if="fieldError('recipient_name')" class="mt-1 text-xs text-sale">{{ fieldError('recipient_name') }}</p>
                        </div>
                        <div>
                            <label for="phone" class="mb-1 block text-sm font-medium">Mobile number</label>
                            <input id="phone" v-model="form.phone" class="field" type="tel" autocomplete="tel" placeholder="01XXXXXXXXX" required data-testid="phone">
                            <p v-if="fieldError('phone')" class="mt-1 text-xs text-sale">{{ fieldError('phone') }}</p>
                        </div>
                        <div class="sm:col-span-2">
                            <label for="address" class="mb-1 block text-sm font-medium">Address</label>
                            <input id="address" v-model="form.address_line" class="field" autocomplete="street-address" placeholder="House, road, area" required data-testid="address">
                            <p v-if="fieldError('address_line')" class="mt-1 text-xs text-sale">{{ fieldError('address_line') }}</p>
                        </div>
                        <div>
                            <label for="city" class="mb-1 block text-sm font-medium">City</label>
                            <select id="city" v-model="form.city" class="field" data-testid="city">
                                <option>Dhaka</option><option>Chattogram</option><option>Sylhet</option>
                            </select>
                        </div>
                        <div>
                            <label for="postal" class="mb-1 block text-sm font-medium">Postcode <span class="text-slate-400">(optional)</span></label>
                            <input id="postal" v-model="form.postal_code" class="field" autocomplete="postal-code">
                        </div>
                        <div class="sm:col-span-2">
                            <label for="notes" class="mb-1 block text-sm font-medium">Delivery note <span class="text-slate-400">(optional)</span></label>
                            <textarea id="notes" v-model="form.notes" rows="2" class="field" placeholder="e.g. Call when you reach the gate" />
                        </div>
                    </div>
                </section>

                <section class="card p-5" aria-labelledby="payment-heading">
                    <h2 id="payment-heading" class="mb-4 flex items-center gap-2 font-bold"><AppIcon name="shield" class="h-5 w-5 text-brand-600" /> Payment</h2>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label v-for="method in PAYMENT_METHODS" :key="method.value"
                               class="flex cursor-pointer items-start gap-3 rounded-xl p-3 ring-1 transition"
                               :class="form.payment_method === method.value ? 'bg-brand-50 ring-2 ring-brand-500' : 'ring-slate-200 hover:ring-slate-400'">
                            <input v-model="form.payment_method" type="radio" name="payment" :value="method.value" class="mt-1 accent-brand-600"
                                   :data-testid="`pay-${method.value}`">
                            <span><span class="block text-sm font-semibold">{{ method.label }}</span><span class="text-xs text-slate-500">{{ method.hint }}</span></span>
                        </label>
                    </div>
                </section>
            </div>

            <aside class="card h-fit p-5 lg:sticky lg:top-28">
                <h2 class="mb-3 font-bold">Order summary</h2>
                <ul class="mb-4 max-h-56 space-y-2 overflow-y-auto text-sm">
                    <li v-for="line in cart.lines" :key="line.product_variant_id" class="flex justify-between gap-3">
                        <span class="text-slate-600"><span class="font-semibold text-ink">{{ line.quantity }}×</span> {{ line.product_name }}</span>
                        <span>{{ money(line.line_subtotal) }}</span>
                    </li>
                </ul>
                <OrderSummary :pricing="cart.pricing" />
                <button type="submit" class="btn btn-primary mt-5 w-full" :disabled="!canPlace" data-testid="place-order">
                    {{ placing ? 'Placing your order…' : `${form.payment_method === 'cod' ? 'Place order' : 'Continue to payment'} · ${money(cart.pricing.grand_total)}` }}
                </button>
                <p class="mt-2 text-center text-xs text-slate-500">Prices are checked again when you place the order.</p>
            </aside>
        </form>
    </div>
</template>
