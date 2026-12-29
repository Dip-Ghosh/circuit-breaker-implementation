<?php

namespace App\Application\Payment;

use App\Application\Payment\Gateways\SandboxPaymentGateway;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Payment\Contracts\PaymentGateway;
use App\Domain\Shared\Exceptions\ShopException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;

/**
 * Starts online payments and, in development, completes them on the sandbox
 * payment page. The gateway's webhook (or the sandbox page, which uses the
 * same code) is what confirms or fails the order.
 */
class PaymentService
{
    public const ONLINE_METHODS = ['stripe', 'bkash', 'sslcommerz'];

    public function __construct(
        private readonly PaymentWebhookService $webhookService,
        private readonly ?PaymentGateway $gateway = null,
    ) {}

    public function gatewayName(): ?string
    {
        return $this->gateway?->name();
    }

    /**
     * Where to send the shopper to pay, or null when nothing is left to pay
     * or no gateway is set up (the order then waits for a webhook).
     */
    public function redirectUrlFor(Order $order, Payment $payment): ?string
    {
        if (! $this->gateway
            || ! in_array($payment->provider, self::ONLINE_METHODS, true)
            || $payment->status !== 'PENDING'
            || $order->status !== OrderStatus::PENDING->value) {
            return null;
        }

        return $this->gateway->hostedPaymentUrl([
            'reference' => (string) $payment->provider_reference,
            'provider' => (string) $payment->provider,
            'order_number' => (string) $order->order_number,
            'amount' => (float) $payment->amount,
            'currency' => (string) $payment->currency,
        ]);
    }

    /**
     * "Pay now" for an order that is still waiting for its online payment.
     *
     * @return array{redirect_url: string, gateway: string, payment: array<string, mixed>}
     */
    public function start(User $user, string $orderNumber): array
    {
        $order = Order::query()
            ->where('user_id', $user->id)
            ->where('order_number', $orderNumber)
            ->first() ?? throw ShopException::notFound('Order not found.');

        if (! in_array($order->payment_method, self::ONLINE_METHODS, true)) {
            throw new ShopException('This order is paid on delivery.', 409);
        }

        $payment = $this->latestPayment($order);
        if (! $payment || $payment->status !== 'PENDING' || $order->status !== OrderStatus::PENDING->value) {
            throw new ShopException('This order is no longer waiting for payment.', 409);
        }

        if (! $this->gateway) {
            throw new ShopException('Online payment is not available right now. Please try again later.', 503);
        }

        return [
            'redirect_url' => (string) $this->redirectUrlFor($order, $payment),
            'gateway' => $this->gateway->name(),
            'payment' => $this->summary($order, $payment),
        ];
    }

    /**
     * What the sandbox payment page shows.
     *
     * @return array<string, mixed>
     */
    public function sandboxSession(User $user, string $reference): array
    {
        [$order, $payment] = $this->sandboxPayment($user, $reference);

        return $this->summary($order, $payment);
    }

    /**
     * The shopper approved or declined the payment on the sandbox page.
     * Handled exactly like a signed webhook from the real gateway.
     *
     * @return array<string, mixed>
     */
    public function completeSandbox(User $user, string $reference, bool $approved): array
    {
        [$order, $payment] = $this->sandboxPayment($user, $reference);

        if ($payment->status !== 'PENDING' || $order->status !== OrderStatus::PENDING->value) {
            throw new ShopException('This payment has already been completed.', 409);
        }

        $result = $this->webhookService->handle((string) $payment->provider, [
            'provider_reference' => (string) $payment->provider_reference,
            'status' => $approved ? 'SUCCEEDED' : 'DECLINED',
            'reason' => $approved ? null : 'The payment was declined on the test payment page.',
            'gateway' => 'sandbox',
        ]);

        return $result + ['payment' => $this->summary($order->refresh(), $payment->refresh())];
    }

    /**
     * @return array{0: Order, 1: Payment}
     */
    private function sandboxPayment(User $user, string $reference): array
    {
        if (! $this->gateway instanceof SandboxPaymentGateway) {
            throw ShopException::notFound('Payment not found.');
        }

        $payment = Payment::query()
            ->with('order')
            ->where('provider_reference', $reference)
            ->whereIn('provider', self::ONLINE_METHODS)
            ->first();

        if (! $payment || ! $payment->order || (int) $payment->order->user_id !== (int) $user->id) {
            throw ShopException::notFound('Payment not found.');
        }

        return [$payment->order, $payment];
    }

    private function latestPayment(Order $order): ?Payment
    {
        return Payment::query()->where('order_id', $order->id)->orderByDesc('id')->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Order $order, Payment $payment): array
    {
        $minutes = (int) config('ecommerce.payments.reconcile_after_minutes', 15);

        return [
            'reference' => $payment->provider_reference,
            'provider' => $payment->provider,
            'status' => $payment->status,
            'amount' => (float) $payment->amount,
            'currency' => $payment->currency,
            'order_number' => $order->order_number,
            'order_status' => $order->status,
            'expires_at' => $order->created_at?->copy()->addMinutes($minutes)->toIso8601String(),
            'redirect_url' => $this->redirectUrlFor($order, $payment),
        ];
    }
}
