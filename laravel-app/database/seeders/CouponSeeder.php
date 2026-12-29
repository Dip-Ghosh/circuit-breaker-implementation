<?php

namespace Database\Seeders;

use App\Modules\Cart\Models\Coupon;
use Illuminate\Database\Seeder;

class CouponSeeder extends Seeder
{
    public function run(): void
    {
        $coupons = [
            [
                'code' => 'WELCOME10',
                'description' => '10% off your first order, up to 300 BDT',
                'discount_type' => 'percent', 'discount_value' => 10,
                'min_order_amount' => 500, 'max_discount_amount' => 300,
                'usage_limit' => null, 'per_user_limit' => 1, 'first_order_only' => true,
                'starts_at' => now()->subMonth(), 'ends_at' => now()->addYear(),
            ],
            [
                'code' => 'SAVE100',
                'description' => '100 BDT off orders of 1,000 BDT or more',
                'discount_type' => 'fixed', 'discount_value' => 100,
                'min_order_amount' => 1000, 'max_discount_amount' => null,
                'usage_limit' => 1000, 'per_user_limit' => 3, 'first_order_only' => false,
                'starts_at' => now()->subMonth(), 'ends_at' => now()->addYear(),
            ],
            [
                'code' => 'BIGBASKET15',
                'description' => '15% off orders of 3,000 BDT or more, up to 750 BDT',
                'discount_type' => 'percent', 'discount_value' => 15,
                'min_order_amount' => 3000, 'max_discount_amount' => 750,
                'usage_limit' => 500, 'per_user_limit' => 2, 'first_order_only' => false,
                'starts_at' => now()->subMonth(), 'ends_at' => now()->addYear(),
            ],
            [
                // Kept for testing the "expired coupon" message
                'code' => 'EID2025',
                'description' => 'Expired Eid offer',
                'discount_type' => 'percent', 'discount_value' => 20,
                'min_order_amount' => 0, 'max_discount_amount' => 500,
                'usage_limit' => null, 'per_user_limit' => 1, 'first_order_only' => false,
                'starts_at' => now()->subYear(), 'ends_at' => now()->subMonths(6),
            ],
        ];

        foreach ($coupons as $coupon) {
            Coupon::updateOrCreate(['code' => $coupon['code']], $coupon + ['is_active' => true]);
        }
    }
}
