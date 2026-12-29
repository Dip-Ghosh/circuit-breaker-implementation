import { expect, test } from '@playwright/test';
import { addFirstInStock, shot } from './helpers';

test('on a phone the categories open in a drawer', async ({ page }) => {
    await page.goto('/store');
    await expect(page.getByTestId('category-sidebar')).toBeHidden();

    await page.getByTestId('open-sidebar').click();
    const drawer = page.getByTestId('sidebar-drawer');
    await expect(drawer).toBeVisible();
    await shot(page, '10-mobile-drawer');

    await drawer.getByRole('link', { name: 'Personal Care' }).click();
    await expect(drawer).toBeHidden();
    await expect(page.getByTestId('listing-title')).toHaveText('Personal Care');

    await addFirstInStock(page);
    await shot(page, '11-mobile-listing');
});
