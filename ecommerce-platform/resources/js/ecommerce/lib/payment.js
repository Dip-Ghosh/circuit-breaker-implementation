export const PAYMENT_LABELS = { cod: 'Cash on delivery', bkash: 'bKash', sslcommerz: 'SSLCommerz', stripe: 'Card' };

/**
 * Sends the shopper to a payment page. Pages inside the storefront (the
 * sandbox) use the router; a real gateway's hosted page is a full redirect.
 */
export function goToPayment(router, url) {
    if (url.startsWith('/store/')) {
        return router.replace(url);
    }
    window.location.assign(url);
    return Promise.resolve();
}
