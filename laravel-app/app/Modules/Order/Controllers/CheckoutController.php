<?php

namespace App\Modules\Order\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Order\Services\CheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class CheckoutController extends Controller
{
    public function __construct(
        private readonly CheckoutService $checkoutService,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $idempotencyKey = (string) $request->header('Idempotency-Key', '');
        if (trim($idempotencyKey) === '') {
            return response()->json([
                'message' => 'Idempotency-Key header is required on checkout requests.',
            ], 400);
        }

        // Zero Client Trust: only accept payment method, shipping address, coupon code, notes.
        // Client-sent prices, discounts, tax, or totals are completely ignored.
        $validated = $request->validate([
            'payment_method' => ['required', 'in:stripe,bkash,sslcommerz,cod'],
            'shipping_address' => ['required', 'array'],
            'shipping_address.recipient_name' => ['required', 'string', 'max:120'],
            'shipping_address.phone' => ['required', 'string', 'max:32'],
            'shipping_address.address_line' => ['required', 'string', 'max:255'],
            'shipping_address.city' => ['required', 'string', 'max:80'],
            'shipping_address.postal_code' => ['nullable', 'string', 'max:20'],
            'coupon_code' => ['nullable', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $result = $this->checkoutService->checkout(
                auth('api')->user(),
                trim($idempotencyKey),
                $validated,
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 422);
        }

        return response()->json($result['body'], $result['http_code'])
            ->header('Idempotency-Replayed', $result['replayed'] ? 'true' : 'false');
    }
}
