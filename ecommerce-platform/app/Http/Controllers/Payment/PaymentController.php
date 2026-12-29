<?php

namespace App\Http\Controllers\Payment;

use App\Application\Payment\PaymentService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    public function __construct(
        private readonly PaymentService $payments,
    ) {}

    /** "Pay now" for a pending online order: returns where to send the shopper. */
    public function start(string $orderNumber): JsonResponse
    {
        return response()->json($this->payments->start($this->user(), $orderNumber));
    }

    public function showSandbox(string $reference): JsonResponse
    {
        return response()->json(['data' => $this->payments->sandboxSession($this->user(), $reference)]);
    }

    public function completeSandbox(Request $request, string $reference): JsonResponse
    {
        $validated = $request->validate([
            'outcome' => ['required', 'in:approved,declined'],
        ]);

        return response()->json(
            $this->payments->completeSandbox($this->user(), $reference, $validated['outcome'] === 'approved')
        );
    }

    private function user(): User
    {
        /** @var User */
        return auth('api')->user();
    }
}
