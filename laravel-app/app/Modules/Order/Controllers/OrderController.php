<?php

namespace App\Modules\Order\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Order\Models\Order;
use Illuminate\Http\JsonResponse;

class OrderController extends Controller
{
    public function index(): JsonResponse
    {
        $orders = Order::with(['items', 'shipments.warehouse:id,code,name,city', 'payments:id,order_id,provider,status,amount'])
            ->where('user_id', auth('api')->id())
            ->orderByDesc('id')
            ->paginate(15);

        return response()->json($orders);
    }

    public function show(string $orderNumber): JsonResponse
    {
        $order = Order::with(['items', 'shipments.warehouse:id,code,name,city', 'shipments.items', 'payments', 'statusHistory'])
            ->where('user_id', auth('api')->id())
            ->where('order_number', $orderNumber)
            ->firstOrFail();

        return response()->json(['data' => $order]);
    }
}
