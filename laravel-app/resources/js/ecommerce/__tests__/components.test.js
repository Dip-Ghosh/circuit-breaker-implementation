import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { mount, RouterLinkStub } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';

vi.mock('../api', () => ({
    default: { get: vi.fn(), post: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}));

const { default: api } = await import('../api');
const { default: QuantityStepper } = await import('../components/QuantityStepper.vue');
const { default: ProductCard } = await import('../components/ProductCard.vue');
const { useCartStore } = await import('../stores/cart');

const product = (overrides = {}) => ({
    id: 1,
    name: 'Miniket Rice',
    slug: 'miniket-rice',
    brand: 'Paddyfield',
    icon: 'pot',
    price: 380,
    compare_at_price: 420,
    discount_percent: 10,
    is_flash_sale: false,
    in_stock: true,
    default_variant_id: 11,
    thumbnail_url: null,
    variants: [{ id: 11, title: '5 kg', available_stock: 3, effective_price: 380 }],
    ...overrides,
});

const cartResponse = (quantity) => ({
    data: {
        cart: {
            item_count: quantity,
            pricing: { items: quantity ? [{ product_variant_id: 11, quantity, line_subtotal: 380 * quantity }] : [], subtotal: 380 * quantity, discount_total: 0, grand_total: 0 },
        },
    },
});

const mountCard = (props) => mount(ProductCard, { props, global: { stubs: { RouterLink: RouterLinkStub } } });

describe('QuantityStepper', () => {
    it('shows the quantity and emits on each button', async () => {
        const wrapper = mount(QuantityStepper, { props: { quantity: 2, label: 'Rice' } });

        expect(wrapper.get('[data-testid="quantity"]').text()).toBe('2');
        await wrapper.get('[data-testid="increment"]').trigger('click');
        await wrapper.get('[data-testid="decrement"]').trigger('click');

        expect(wrapper.emitted('increment')).toHaveLength(1);
        expect(wrapper.emitted('decrement')).toHaveLength(1);
    });

    it('turns minus into remove at one, and stops at the maximum', () => {
        const wrapper = mount(QuantityStepper, { props: { quantity: 1, max: 1, label: 'Rice' } });

        expect(wrapper.get('[data-testid="decrement"]').attributes('aria-label')).toBe('Remove Rice');
        expect(wrapper.get('[data-testid="increment"]').attributes('disabled')).toBeDefined();
    });

    it('disables both buttons while busy', () => {
        const wrapper = mount(QuantityStepper, { props: { quantity: 3, busy: true } });

        expect(wrapper.get('[data-testid="increment"]').attributes('disabled')).toBeDefined();
        expect(wrapper.get('[data-testid="decrement"]').attributes('disabled')).toBeDefined();
    });
});

describe('ProductCard', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
    });

    it('shows price, old price, discount and pack size', () => {
        const wrapper = mountCard({ product: product() });

        expect(wrapper.text()).toContain('Miniket Rice');
        expect(wrapper.text()).toContain('10% off');
        expect(wrapper.text()).toContain('5 kg');
        expect(wrapper.get('[data-testid="price"]').text()).toBe('৳380');
        expect(wrapper.text()).toContain('৳420');
    });

    it('swaps "Add to cart" for a stepper once added', async () => {
        api.post.mockResolvedValue(cartResponse(1));
        const wrapper = mountCard({ product: product() });

        await wrapper.get('[data-testid="add-to-cart"]').trigger('click');
        await vi.waitFor(() => expect(wrapper.find('[data-testid="quantity-stepper"]').exists()).toBe(true));

        expect(api.post).toHaveBeenCalledWith('/cart/items', { product_variant_id: 11, quantity: 1 });
        expect(wrapper.get('[data-testid="quantity"]').text()).toBe('1');
        expect(wrapper.find('[data-testid="add-to-cart"]').exists()).toBe(false);
    });

    it('stops the stepper at the stock left', async () => {
        useCartStore().setCart(cartResponse(3).data.cart);
        const wrapper = mountCard({ product: product() });
        await wrapper.vm.$nextTick();

        expect(wrapper.get('[data-testid="increment"]').attributes('disabled')).toBeDefined();
    });

    it('cannot be added when out of stock', () => {
        const wrapper = mountCard({ product: product({ in_stock: false }) });

        expect(wrapper.find('[data-testid="add-to-cart"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Out of stock');
    });
});
