<?php

namespace App\Domain\Payment\Contracts;

/**
 * A payment provider that takes the shopper to a hosted payment page and
 * reports the result back through a signed webhook.
 */
interface PaymentGateway
{
    /** A short name for logs and the API, for example "sandbox". */
    public function name(): string;

    /**
     * The URL to send the shopper to so they can pay.
     *
     * @param  array{reference: string, provider: string, order_number: string, amount: float, currency: string}  $payment
     */
    public function hostedPaymentUrl(array $payment): string;
}
