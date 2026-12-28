<?php

namespace App\Modules\Admin\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Order\Enums\OrderStatus;
use App\Modules\Order\Models\Order;
use App\Modules\Order\Models\OrderItem;
use App\Modules\Order\Services\OrderStateMachine;
use App\Modules\Payment\Services\RefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class AdminOrderController extends Controller
{
    public function __construct(
        private readonly OrderStateMachine $stateMachine,
        private readonly RefundService $refundService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $orders = Order::with([
            'user:id,name,email',
            'items',
            'shipments.warehouse:id,code,name,city',
            'shipments.items',
            'payments:id,order_id,provider,status,amount,provider_reference',
        ])
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', strtoupper($status)))
            ->orderByDesc('id')
            ->paginate(20);

        return response()->json($orders);
    }

    public function transition(Request $request, int $orderId): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $order = Order::findOrFail($orderId);
        $target = OrderStatus::tryFrom(strtoupper($validated['status']));

        if (! $target) {
            return response()->json(['message' => 'Unknown order status.'], 422);
        }

        try {
            $updated = $this->stateMachine->transition($order, $target, auth('api')->id(), $validated['reason'] ?? null);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 422);
        }

        return response()->json(['data' => $updated->load(['shipments.warehouse', 'statusHistory'])]);
    }

    public function refundItem(Request $request, int $orderId): JsonResponse
    {
        $validated = $request->validate([
            'order_item_id' => ['required', 'integer'],
            'quantity' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $order = Order::findOrFail($orderId);
        $item = OrderItem::findOrFail((int) $validated['order_item_id']);

        try {
            $refund = $this->refundService->refundOrderItem(
                $order,
                $item,
                (int) $validated['quantity'],
                auth('api')->id(),
                $validated['reason'] ?? null,
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 422);
        }

        return response()->json(['data' => $refund], 201);
    }
}
