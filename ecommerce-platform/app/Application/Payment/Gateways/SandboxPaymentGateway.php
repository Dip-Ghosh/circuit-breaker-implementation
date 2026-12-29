<?php

namespace App\Application\Payment\Gateways;

use App\Domain\Payment\Contracts\PaymentGateway;

/**
 * A stand-in for Stripe, bKash and SSLCommerz in development and testing.
 * Its payment page lives in the storefront (/store/pay/{reference}) and lets
 * the shopper approve or decline a payment without any money changing hands.
 * The result goes through the same code as a real gateway's webhook.
 *
 * Never bound in production: see AppServiceProvider.
 */
class SandboxPaymentGateway implements PaymentGateway
{
    public function name(): string
    {
        return 'sandbox';
    }

    public function hostedPaymentUrl(array $payment): string
    {
        return '/store/pay/'.rawurlencode($payment['reference']);
    }
}
