import { expect } from '@playwright/test';

/** Screenshot for the shared test report, once drawers and toasts have finished moving. */
export async function shot(page, name) {
    await page.evaluate(() => Promise.all(document.getAnimations().map((a) => a.finished.catch(() => {}))));
    await page.screenshot({ path: `e2e/screenshots/${name}.png`, fullPage: false });
}

/** Prices shown as "৳1,250" → 1250. */
export const taka = (text) => Number(text.replace(/[^\d.]/g, ''));

export async function cartCount(page) {
    return Number(await page.getByTestId('cart-count').textContent());
}

export async function addFirstInStock(page, scope = page) {
    const candidate = scope.getByTestId('product-card').filter({ has: page.getByTestId('add-to-cart') }).first();
    // Pin the card by product: once added it loses its button, and the filter above would move on.
    const slug = await candidate.getAttribute('data-product');
    const card = scope.locator(`[data-testid="product-card"][data-product="${slug}"]`).first();
    const name = (await card.locator('a.line-clamp-2').textContent()).trim();
    await card.getByTestId('add-to-cart').click();
    await expect(card.getByTestId('quantity')).toHaveText('1');
    return { card, name };
}
