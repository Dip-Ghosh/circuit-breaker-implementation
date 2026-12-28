<?php

namespace App\Modules\Payment\Services;

use App\Models\User;
use App\Modules\Order\Models\Order;

/**
 * Basic Cash-on-Delivery (COD) fraud & risk scoring hook (0 - 100 scale).
 */
class CodRiskScorer
{
    /**
     * @param  array<string, mixed>  $shippingAddress
     * @return array{score: int, allowed: bool, flags: array<int, string>}
     */
    public function evaluate(User $user, float $grandTotal, array $shippingAddress): array
    {
        $score = 0;
        $flags = [];

        $maxCod = (float) config('ecommerce.payments.cod.max_order_amount', 25000.00);
        if ($grandTotal > $maxCod) {
            $score += 50;
            $flags[] = "Order amount exceeds COD limit ({$maxCod}).";
        } elseif ($grandTotal > ($maxCod * 0.6)) {
            $score += 20;
            $flags[] = 'High-value COD order.';
        }

        // New account risk
        if ($user->created_at && $user->created_at->gt(now()->subHours(24))) {
            $score += 20;
            $flags[] = 'Account created within last 24 hours.';
        }

        // Past failed/cancelled order history
        $cancelledCount = Order::where('user_id', $user->id)
            ->whereIn('status', ['CANCELLED', 'FAILED'])
            ->where('created_at', '>=', now()->subDays(30))
            ->count();

        if ($cancelledCount >= 2) {
            $score += 35;
            $flags[] = "Multiple recent cancelled/failed orders ({$cancelledCount}).";
        }

        // Phone verification missing
        if (empty($shippingAddress['phone']) && empty($user->phone)) {
            $score += 15;
            $flags[] = 'Missing contact phone number.';
        }

        $score = min(100, $score);
        $threshold = (int) config('ecommerce.payments.cod.high_risk_score_threshold', 70);

        return [
            'score' => $score,
            'allowed' => $score < $threshold,
            'flags' => $flags,
        ];
    }
}
