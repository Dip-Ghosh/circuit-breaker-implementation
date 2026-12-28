<?php

namespace App\Modules\Payment\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Payment\Services\PaymentWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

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
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 422);
        }

        return response()->json($result);
    }
}
