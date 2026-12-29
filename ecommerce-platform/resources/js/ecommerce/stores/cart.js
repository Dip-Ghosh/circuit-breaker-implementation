import { defineStore } from 'pinia';
import api from '../api';
import { errorMessage } from '../lib/format';
import { useUiStore } from './ui';

const EMPTY_PRICING = {
    currency: 'BDT',
    items: [],
    subtotal: 0,
    discount_total: 0,
    tax_total: 0,
    shipping_total: 0,
    grand_total: 0,
    coupon: null,
    coupon_error: null,
};

/**
 * The shopper's cart. The server is the only source of prices and stock:
 * every change sends the new quantity and stores the cart the API returns.
 * Guest carts ride on an HTTP-only cookie, so nothing is kept in localStorage.
 */
export const useCartStore = defineStore('cart', {
    state: () => ({
        cart: null,
        loaded: false,
        busy: {}, // variantId -> true while a change is in flight
    }),

    getters: {
        pricing: (state) => state.cart?.pricing ?? EMPTY_PRICING,
        lines() {
            return this.pricing.items;
        },
        itemCount: (state) => state.cart?.item_count ?? 0,
        isEmpty() {
            return this.lines.length === 0;
        },
        quantityOf() {
            const byVariant = Object.fromEntries(this.lines.map((l) => [l.product_variant_id, l.quantity]));
            return (variantId) => byVariant[variantId] ?? 0;
        },
        freeShippingThreshold: (state) => Number(state.cart?.free_shipping_threshold ?? 2000),
        /** How much more to spend for free delivery (0 once reached). */
        amountToFreeShipping() {
            const spend = this.pricing.subtotal - this.pricing.discount_total;
            return Math.max(0, Math.round((this.freeShippingThreshold - spend) * 100) / 100);
        },
        freeShippingProgress() {
            const spend = this.pricing.subtotal - this.pricing.discount_total;
            return Math.min(100, Math.round((spend / this.freeShippingThreshold) * 100));
        },
        isBusy: (state) => (variantId) => Boolean(state.busy[variantId]),
    },

    actions: {
        setCart(cart) {
            this.cart = cart;
            this.loaded = true;
        },

        async fetchCart() {
            const { data } = await api.get('/cart');
            this.setCart(data.cart);
            return this.cart;
        },

        async run(variantId, request, successMessage) {
            const ui = useUiStore();
            this.busy = { ...this.busy, [variantId]: true };
            try {
                const { data } = await request();
                this.setCart(data.cart);
                if (successMessage) ui.toast(successMessage, 'success');
                return true;
            } catch (error) {
                ui.toast(errorMessage(error), 'error');
                return false;
            } finally {
                const { [variantId]: _, ...rest } = this.busy;
                this.busy = rest;
            }
        },

        add(variantId, quantity = 1, productName = null) {
            return this.run(
                variantId,
                () => api.post('/cart/items', { product_variant_id: variantId, quantity }),
                productName ? `${productName} added to your cart` : null,
            );
        },

        setQuantity(variantId, quantity) {
            if (quantity <= 0) return this.remove(variantId);
            return this.run(variantId, () => api.patch(`/cart/items/${variantId}`, { quantity }));
        },

        increment(variantId) {
            return this.setQuantity(variantId, this.quantityOf(variantId) + 1);
        },

        decrement(variantId) {
            return this.setQuantity(variantId, this.quantityOf(variantId) - 1);
        },

        remove(variantId) {
            return this.run(variantId, () => api.delete(`/cart/items/${variantId}`));
        },

        async applyCoupon(code) {
            const ui = useUiStore();
            try {
                const { data } = await api.post('/cart/coupon', { coupon_code: code || null });
                this.setCart(data.cart);
                const error = this.pricing.coupon_error;
                if (code && error) ui.toast(error, 'error');
                else if (code) ui.toast(`Coupon ${this.pricing.coupon?.code ?? code} applied`, 'success');
                return !error;
            } catch (error) {
                ui.toast(errorMessage(error), 'error');
                return false;
            }
        },

        /** After checkout the server converts the cart; start a fresh one locally. */
        reset() {
            this.cart = null;
        },
    },
});
