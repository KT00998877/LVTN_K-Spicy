<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Cộng điểm thưởng cho một đơn đã hoàn tất.
 *
 * Idempotent qua orders.points_awarded: đơn đã cộng điểm thì bỏ qua,
 * tránh cộng trùng khi vừa thanh toán vừa xác nhận nhận hàng.
 */
class LoyaltyPointService
{
    public function awardForOrder(Order $order, ?User $actor = null): int
    {
        if (!$order->customer_id || (int) $order->points_awarded > 0) {
            return 0;
        }

        return DB::transaction(function () use ($order, $actor) {
            $locked = Order::lockForUpdate()->find($order->id);
            if (!$locked || (int) $locked->points_awarded > 0 || !$locked->customer_id) {
                return 0;
            }

            $customer = User::whereKey($locked->customer_id)->lockForUpdate()->first();
            if (!$customer) {
                return 0;
            }

            $basePoints = OnlineOrderService::calculatePoints((float) $locked->total_amount);
            if ($basePoints <= 0) {
                return 0;
            }

            $tierService = app(LoyaltyTierService::class);
            $points = $tierService->applyPointMultiplier($customer, $basePoints);
            if ($points <= 0) {
                return 0;
            }

            $now = now();
            $newBalance = ((int) ($customer->loyalty_points ?? 0)) + $points;
            $customer->forceFill(['loyalty_points' => $newBalance])->save();

            DB::table('loyalty_point_ledger')->insert([
                'user_id'       => $customer->id,
                'order_id'      => $locked->id,
                'type'          => 'EARN',
                'points'        => $points,
                'balance_after' => $newBalance,
                'reason'        => $basePoints !== $points
                    ? sprintf('Tích điểm đơn #%s (%d → %d điểm, áp hệ số %s)', $locked->code, $basePoints, $points, $customer->tier?->name ?? 'Đồng')
                    : 'Tích điểm khi thanh toán đơn #'.$locked->code,
                'actor_id'      => $actor?->id ?? $customer->id,
                'created_at'    => $now,
            ]);

            $locked->forceFill(['points_awarded' => $points])->save();

            $spentNow = (int) max(0, round((float) ($locked->subtotal ?? 0) - (float) ($locked->discount_amount ?? 0)));
            $tierService->recordSpend($customer, $spentNow);
            $tierService->evaluateAndUpgrade($customer);

            return $points;
        });
    }
}
