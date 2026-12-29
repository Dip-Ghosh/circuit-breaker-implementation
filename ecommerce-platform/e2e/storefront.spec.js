import { expect, test } from '@playwright/test';
import { addFirstInStock, cartCount, shot, taka } from './helpers';

test.describe('browsing', () => {
    test('home page shows departments, sidebar and deals', async ({ page }) => {
        await page.goto('/store');

        await expect(page.getByRole('heading', { name: /Your weekly shop/ })).toBeVisible();
        await expect(page.getByTestId('category-sidebar')).toBeVisible();
        await expect(page.getByTestId('department-tile')).toHaveCount(10);
        await expect(page.getByRole('region', { name: 'Flash deals' }).getByTestId('product-card').first()).toBeVisible();
        await expect(page.getByTestId('cart-count')).toHaveText('0');
        await shot(page, '01-home');
    });

    test('sidebar opens a department and its categories', async ({ page }) => {
        await page.goto('/store');
        const sidebar = page.getByTestId('category-sidebar');

        await sidebar.getByRole('link', { name: 'Dairy & Eggs' }).click();
        await expect(page).toHaveURL(/\/store\/c\/dairy-eggs$/);
        await expect(page.getByTestId('listing-title')).toHaveText('Dairy & Eggs');
        await expect(page.getByTestId('product-grid').getByTestId('product-card').first()).toBeVisible();

        // The department is expanded, so its categories can be picked.
        const child = sidebar.getByRole('link', { name: /^Eggs/ });
        await child.click();
        await expect(page.getByTestId('listing-title')).toHaveText('Eggs');
        await expect(sidebar.getByRole('link', { name: /^Eggs/ })).toHaveClass(/text-brand-700/);
        await shot(page, '02-category-sidebar');
    });

    test('search finds products whatever the case, and says when nothing matches', async ({ page }) => {
        await page.goto('/store');
        await page.getByTestId('search-input').fill('RICE');
        await page.getByTestId('search-input').press('Enter');

        await expect(page).toHaveURL(/search\?q=RICE/);
        await expect(page.getByTestId('listing-title')).toHaveText('Results for “RICE”');
        await expect(page.getByTestId('product-grid').getByTestId('product-card').first()).toBeVisible();
        const names = await page.getByTestId('product-card').locator('a.line-clamp-2').allTextContents();
        expect(names.length).toBeGreaterThan(2);
        expect(names.every((n) => /rice/i.test(n))).toBe(true);
        await shot(page, '03-search');

        await page.getByTestId('search-input').fill('zzzz-nothing');
        await page.getByTestId('search-input').press('Enter');
        await expect(page.getByTestId('no-results')).toBeVisible();
    });

    test('sort by price and filter by brand', async ({ page }) => {
        await page.goto('/store/c/cooking-essentials');
        // Wait for the re-sorted results to arrive, not just the URL change.
        await Promise.all([
            page.waitForResponse((r) => r.url().includes('/catalog/products') && r.url().includes('sort=price_asc')),
            page.getByTestId('sort').selectOption('price_asc'),
        ]);
        await expect(page).toHaveURL(/sort=price_asc/);
        await expect(page.getByTestId('product-grid')).not.toHaveClass(/opacity-60/);
        await expect(page.getByTestId('product-card').first()).toBeVisible();

        const prices = (await page.getByTestId('price').allTextContents()).map(taka);
        expect(prices).toEqual([...prices].sort((a, b) => a - b));

        const filters = page.getByTestId('filters');
        const firstBrand = filters.getByRole('checkbox').first();
        const brandName = (await filters.locator('label').first().locator('span').first().textContent()).trim();
        await firstBrand.check();
        await expect(page).toHaveURL(/brand=/);
        await expect(page.getByTestId('product-grid')).not.toHaveClass(/opacity-60/);
        const brands = await page.getByTestId('product-card').locator('p.uppercase').allTextContents();
        expect(brands.every((b) => b.trim() === brandName)).toBe(true);
    });
});

test.describe('cart', () => {
    test('add to cart turns into a stepper and updates the header', async ({ page }) => {
        await page.goto('/store/c/fruits-vegetables');

        const { card, name } = await addFirstInStock(page);
        await expect(page.getByTestId('toast').filter({ hasText: `${name} added to your cart` })).toBeVisible();
        expect(await cartCount(page)).toBe(1);

        await card.getByTestId('increment').click();
        await expect(card.getByTestId('quantity')).toHaveText('2');
        expect(await cartCount(page)).toBe(2);
        await shot(page, '04-add-to-cart-stepper');

        await card.getByTestId('decrement').click();
        await expect(card.getByTestId('quantity')).toHaveText('1');
        await card.getByTestId('decrement').click(); // at 1 this removes the item
        await expect(card.getByTestId('add-to-cart')).toBeVisible();
        await expect(page.getByTestId('cart-count')).toHaveText('0');
    });

    test('cart drawer lists items and the free-delivery progress', async ({ page }) => {
        await page.goto('/store/c/snacks-beverages');
        await addFirstInStock(page);

        await page.getByTestId('cart-button').click();
        const drawer = page.getByTestId('cart-drawer');
        await expect(drawer).toBeVisible();
        await expect(drawer.getByTestId('cart-line')).toHaveCount(1);
        await expect(drawer.getByTestId('free-delivery')).toContainText(/more for free delivery/);
        await shot(page, '05-cart-drawer');

        await drawer.getByTestId('remove-line').click();
        await expect(drawer.getByText('Your cart is empty')).toBeVisible();
    });

    test('product page: pick a size and add it', async ({ page }) => {
        await page.goto('/store/search?q=Miniket');
        await page.getByTestId('product-card').first().locator('a.line-clamp-2').click();

        await expect(page.getByTestId('product-title')).toHaveText('Miniket Rice');
        const options = page.getByTestId('variant-option');
        if (await options.count() > 1) {
            await options.nth(1).click();
            await expect(options.nth(1)).toHaveClass(/ring-brand-500/);
        }
        const buyBox = page.getByTestId('buy-box');
        await buyBox.getByTestId('add-to-cart').click();
        await expect(buyBox.getByTestId('quantity')).toHaveText('1');
        expect(await cartCount(page)).toBe(1);
        await expect(page.getByRole('region', { name: 'You might also like' })).toBeVisible();
        await shot(page, '06-product-page');
    });

    test('cart page applies a coupon and shows the new total', async ({ page }) => {
        await page.goto('/store/search?q=Basmati');
        const card = page.getByTestId('product-card').first();
        await card.getByTestId('add-to-cart').click();
        await expect(card.getByTestId('quantity')).toHaveText('1');
        for (let i = 0; i < 3; i++) await card.getByTestId('increment').click();
        await expect(card.getByTestId('quantity')).toHaveText('4');

        await page.goto('/store/cart');
        await expect(page.getByTestId('cart-line')).toHaveCount(1);
        const before = taka(await page.getByTestId('grand-total').textContent());
        await page.getByTestId('coupon-input').fill('SAVE100');
        await page.getByRole('button', { name: 'Apply' }).click();
        await expect(page.getByTestId('order-summary')).toContainText('SAVE100');
        const after = taka(await page.getByTestId('grand-total').textContent());
        expect(after).toBeLessThan(before);
        await shot(page, '07-cart-coupon');
    });
});

test.describe('checkout', () => {
    test('a guest signs in at checkout and places a cash-on-delivery order', async ({ page }) => {
        await page.goto('/store/c/bakery');
        await addFirstInStock(page);

        await page.getByTestId('cart-button').click();
        await page.getByTestId('drawer-checkout').click();

        // Checkout needs an account: sign in, then come straight back.
        await expect(page).toHaveURL(/\/store\/login\?redirect=/);
        await page.getByTestId('login-email').fill('customer@example.com');
        await page.getByTestId('login-password').fill('password');
        await page.getByTestId('login-submit').click();
        await expect(page).toHaveURL(/\/store\/checkout$/);

        // The guest cart was merged into the account.
        expect(await cartCount(page)).toBeGreaterThanOrEqual(1);

        await page.getByTestId('recipient').fill('Nusrat Jahan');
        await page.getByTestId('phone').fill('01711000000');
        await page.getByTestId('address').fill('House 12, Road 5, Dhanmondi');
        await page.getByTestId('pay-cod').check();
        await shot(page, '08-checkout');

        await page.getByTestId('place-order').click();
        await expect(page.getByTestId('order-placed')).toBeVisible();
        await expect(page.getByTestId('order-status')).toHaveText('Confirmed');
        await expect(page.getByTestId('cart-count')).toHaveText('0');
        const orderNumber = (await page.getByTestId('order-number').textContent()).trim();
        await shot(page, '09-order-placed');

        await page.getByTestId('account-menu').click();
        await page.getByRole('link', { name: 'Your orders' }).click();
        await expect(page.getByTestId('order-row').filter({ hasText: orderNumber })).toBeVisible();
    });
});
