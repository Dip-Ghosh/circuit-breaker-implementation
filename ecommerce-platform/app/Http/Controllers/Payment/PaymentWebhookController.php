<?php

namespace App\Http\Controllers\Payment;

use App\Application\Payment\PaymentWebhookService;
use App\Domain\Shared\Exceptions\ShopException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentWebhookController extends Controller
{
    public function __construct(
        private readonly PaymentWebhookService $webhookService,
    ) {}

    public function handle(Request $request, string $provider): JsonResponse
    {
        if (! in_array($provider, ['stripe', 'bkash', 'sslcommerz'], true)) {
            return response()->json(['message' => 'Unsupported payment provider.'], 404);
        }

        $signature = $request->header('X-Webhook-Signature');
        if (! $this->webhookService->verifySignature($provider, $request->getContent(), $signature)) {
            return response()->json(['message' => 'Invalid webhook signature.'], 401);
        }

        try {
            $result = $this->webhookService->handle($provider, $request->all());
        } catch (ShopException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status());
        }

        return response()->json($result);
    }
}
