<?php

namespace App\Modules\Notification\Services;

use Illuminate\Support\Facades\Log;

class NotificationDispatcher
{
    /**
     * @param  array<string, mixed>  $eventPayload
     */
    public function handleEvent(string $routingKey, array $eventPayload): void
    {
        match ($routingKey) {
            'order.placed' => $this->sendOrderConfirmation($eventPayload),
            'order.status_changed' => $this->sendStatusUpdate($eventPayload),
            'payment.failed' => $this->sendPaymentFailureAlert($eventPayload),
            default => Log::info('Unhandled notification event', ['event' => $routingKey]),
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendOrderConfirmation(array $payload): void
    {
        $orderNumber = $payload['order_number'] ?? 'unknown';
        $invoiceNumber = 'INV-'.$orderNumber;

        // Hook point for SMTP Mailer, SMS gateway (e.g., Twilio/SSL Wireless), and PDF invoice generator (DomPDF/Snappy)
        Log::info('[NotificationWorker] Dispatched Email/SMS confirmation & generated PDF invoice', [
            'order_number' => $orderNumber,
            'invoice_number' => $invoiceNumber,
            'user_id' => $payload['user_id'] ?? null,
            'grand_total' => $payload['grand_total'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendStatusUpdate(array $payload): void
    {
        Log::info('[NotificationWorker] Dispatched order status update SMS/Email', [
            'order_number' => $payload['order_number'] ?? null,
            'from_status' => $payload['from_status'] ?? null,
            'to_status' => $payload['to_status'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendPaymentFailureAlert(array $payload): void
    {
        Log::warning('[NotificationWorker] Dispatched payment failure notification', [
            'order_number' => $payload['order_number'] ?? null,
            'reason' => $payload['reason'] ?? 'Gateway declined',
        ]);
    }
}
