import { defineStore } from 'pinia';
import api from '../api';

export const useCartStore = defineStore('cart', {
    state: () => ({
        cart: null,
        mergeNotices: [],
        loading: false,
    }),

    getters: {
        itemCount: (state) => state.cart?.item_count ?? 0,
        items: (state) => state.cart?.pricing?.items ?? [],
        pricing: (state) => state.cart?.pricing ?? {
            currency: 'BDT',
            subtotal: 0,
            discount_total: 0,
            tax_total: 0,
            shipping_total: 0,
            grand_total: 0,
            coupon: null,
            coupon_error: null,
        },
    },

    actions: {
        setFromServer(cart, notices = []) {
            this.cart = cart;
            if (Array.isArray(notices) && notices.length > 0) {
                this.mergeNotices = notices;
            }
        },

        clearNotices() {
            this.mergeNotices = [];
        },

        async fetchCart() {
            this.loading = true;
            try {
                const { data } = await api.get('/cart');
                this.cart = data.cart;
            } finally {
                this.loading = false;
            }
        },

        async addItem(variantId, quantity = 1) {
            const { data } = await api.post('/cart/items', {
                product_variant_id: variantId,
                quantity,
            });
            this.cart = data.cart;
            return data.cart;
        },

        async updateItem(variantId, quantity) {
            const { data } = await api.patch(`/cart/items/${variantId}`, { quantity });
            this.cart = data.cart;
            return data.cart;
        },

        async applyCoupon(code) {
            const { data } = await api.post('/cart/coupon', { coupon_code: code || null });
            this.cart = data.cart;
            return data.cart;
        },
    },
});
