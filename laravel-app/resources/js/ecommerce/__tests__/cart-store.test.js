import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { createPinia, setActivePinia } from 'pinia';

vi.mock('../api', () => ({
    default: { get: vi.fn(), post: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}));

const { default: api } = await import('../api');
const { useCartStore } = await import('../stores/cart');
const { useUiStore } = await import('../stores/ui');

const line = (variantId, quantity, price = 100) => ({
    product_variant_id: variantId,
    product_name: `Item ${variantId}`,
    quantity,
    unit_price: price,
    line_subtotal: price * quantity,
    available_stock: 20,
});

const cartWith = (lines, extra = {}) => ({
    data: {
        cart: {
            id: 1,
            item_count: lines.reduce((n, l) => n + l.quantity, 0),
            free_shipping_threshold: 2000,
            pricing: {
                currency: 'BDT',
                items: lines,
                subtotal: lines.reduce((n, l) => n + l.line_subtotal, 0),
                discount_total: 0,
                tax_total: 0,
                shipping_total: 80,
                grand_total: 0,
                coupon: null,
                coupon_error: null,
                ...extra,
            },
        },
    },
});

describe('cart store', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
    });

    it('starts empty with a zero total', () => {
        const cart = useCartStore();
        expect(cart.itemCount).toBe(0);
        expect(cart.isEmpty).toBe(true);
        expect(cart.pricing.grand_total).toBe(0);
        expect(cart.quantityOf(5)).toBe(0);
    });

    it('adds an item and keeps the cart the server returns', async () => {
        api.post.mockResolvedValue(cartWith([line(7, 1)]));
        const cart = useCartStore();

        await cart.add(7, 1, 'Miniket Rice');

        expect(api.post).toHaveBeenCalledWith('/cart/items', { product_variant_id: 7, quantity: 1 });
        expect(cart.quantityOf(7)).toBe(1);
        expect(cart.itemCount).toBe(1);
        expect(useUiStore().toasts[0]).toMatchObject({ message: 'Miniket Rice added to your cart', tone: 'success' });
    });

    it('increments and decrements by sending the new quantity', async () => {
        const cart = useCartStore();
        cart.setCart(cartWith([line(7, 2)]).data.cart);
        api.patch.mockResolvedValue(cartWith([line(7, 3)]));

        await cart.increment(7);
        expect(api.patch).toHaveBeenLastCalledWith('/cart/items/7', { quantity: 3 });

        api.patch.mockResolvedValue(cartWith([line(7, 2)]));
        await cart.decrement(7);
        expect(api.patch).toHaveBeenLastCalledWith('/cart/items/7', { quantity: 2 });
        expect(cart.quantityOf(7)).toBe(2);
    });

    it('removes the line when the quantity drops to zero', async () => {
        const cart = useCartStore();
        cart.setCart(cartWith([line(7, 1)]).data.cart);
        api.delete.mockResolvedValue(cartWith([]));

        await cart.decrement(7);

        expect(api.delete).toHaveBeenCalledWith('/cart/items/7');
        expect(api.patch).not.toHaveBeenCalled();
        expect(cart.isEmpty).toBe(true);
    });

    it('shows the server message and keeps the old cart when a change fails', async () => {
        const cart = useCartStore();
        cart.setCart(cartWith([line(7, 20)]).data.cart);
        api.patch.mockRejectedValue({ response: { status: 422, data: { message: 'Only 20 left in stock.' } } });

        const ok = await cart.increment(7);

        expect(ok).toBe(false);
        expect(cart.quantityOf(7)).toBe(20);
        expect(cart.isBusy(7)).toBe(false);
        expect(useUiStore().toasts.at(-1)).toMatchObject({ message: 'Only 20 left in stock.', tone: 'error' });
    });

    it('marks a variant busy while its request is in flight', async () => {
        let resolve;
        api.post.mockReturnValue(new Promise((r) => { resolve = r; }));
        const cart = useCartStore();

        const pending = cart.add(9);
        expect(cart.isBusy(9)).toBe(true);
        resolve(cartWith([line(9, 1)]));
        await pending;
        expect(cart.isBusy(9)).toBe(false);
    });

    it('works out how far the shopper is from free delivery', () => {
        const cart = useCartStore();
        cart.setCart(cartWith([line(1, 3, 500)]).data.cart); // ৳1,500 of ৳2,000

        expect(cart.amountToFreeShipping).toBe(500);
        expect(cart.freeShippingProgress).toBe(75);

        cart.setCart(cartWith([line(1, 5, 500)]).data.cart);
        expect(cart.amountToFreeShipping).toBe(0);
        expect(cart.freeShippingProgress).toBe(100);
    });

    it('reports an invalid coupon', async () => {
        api.post.mockResolvedValue(cartWith([line(1, 1)], { coupon_error: 'Coupon has expired.' }));
        const cart = useCartStore();

        const ok = await cart.applyCoupon('EID2025');

        expect(ok).toBe(false);
        expect(useUiStore().toasts.at(-1)).toMatchObject({ message: 'Coupon has expired.', tone: 'error' });
    });
});
