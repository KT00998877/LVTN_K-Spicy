<?php

namespace App\Services;

use App\Events\CustomerOrderNotificationCreated;
use App\Models\{Order, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CustomerOrderNotificationService
{
    public function deliveryFailed(Order $order, bool $needsRefund, bool $customerRefused = false): void
    {
        if (!$order->customer_id) return;

        $id = (string) Str::uuid();
        $createdAt = now();
        $deliveryLabel = $order->order_type === 'TAKEAWAY' ? 'nhận hàng' : 'giao hàng';
        $data = [
            'event' => 'DELIVERY_FAILED',
            'order_id' => (int) $order->id,
            'order_code' => $order->code,
            'name' => 'Đơn '.$deliveryLabel.' không thành công',
            'message' => $customerRefused
                ? "Đơn {$order->code} đã kết thúc vì bạn từ chối nhận hàng.".($order->payment_method === 'COD'
                    ? ' COD đã bị khóa đến khi quản lý mở lại; điểm tương ứng đơn đã được trừ nếu còn số dư. Đơn đặt tiếp theo sẽ có phụ phí 20.000đ.'
                    : ' Khoản thanh toán online không được hoàn lại; tài khoản không bị phạt thêm.')
                : ($needsRefund
                ? "Đơn {$order->code} {$deliveryLabel} không thành công. Nhà hàng đang xử lý hoàn tiền cho khoản đã thanh toán."
                : "Đơn {$order->code} {$deliveryLabel} không thành công và đã được kết thúc. Vui lòng xem chi tiết đơn."),
            'cta_text' => 'Xem đơn hàng',
            'url' => '/tai-khoan/don-hang/'.$order->id,
        ];
        $inserted = DB::table('notifications')->insertOrIgnore([
            'id' => $id, 'type' => 'customer.order', 'notifiable_type' => User::class,
            'notifiable_id' => $order->customer_id,
            'data' => json_encode($data, JSON_THROW_ON_ERROR),
            'deduplication_key' => 'DELIVERY_FAILED:'.$order->id.':'.$order->customer_id,
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        if ($inserted) CustomerOrderNotificationCreated::dispatch((int) $order->customer_id, [
            'id' => $id, 'data' => $data, 'read_at' => null,
            'created_at' => $createdAt->toIso8601String(),
        ]);
    }

    public function itemCancelled(Order $order, \App\Models\OrderItem $item): void
    {
        if (!$order->customer_id) return;

        $id = (string) Str::uuid();
        $createdAt = now();
        $data = [
            'event' => 'ORDER_ITEM_CANCELLED',
            'order_id' => (int) $order->id,
            'order_code' => $order->code,
            'name' => 'Món trong đơn đã bị hủy',
            'message' => "Nhà hàng xin lỗi: món {$item->item_name} trong đơn {$order->code} không thể phục vụ vì {$item->cancellation_reason}. Tổng tiền đã được cập nhật.",
            'cta_text' => 'Xem đơn hàng',
            'url' => '/tai-khoan/don-hang/'.$order->id,
        ];
        $inserted = DB::table('notifications')->insertOrIgnore([
            'id' => $id,
            'type' => 'customer.order',
            'notifiable_type' => User::class,
            'notifiable_id' => $order->customer_id,
            'data' => json_encode($data, JSON_THROW_ON_ERROR),
            'deduplication_key' => 'ORDER_ITEM_CANCELLED:'.$item->id.':'.$order->customer_id,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
        if ($inserted) {
            CustomerOrderNotificationCreated::dispatch((int) $order->customer_id, [
                'id' => $id, 'data' => $data, 'read_at' => null,
                'created_at' => $createdAt->toIso8601String(),
            ]);
        }
    }

    public function refundCompleted(Order $order): void
    {
        if (!$order->customer_id) return;

        $id = (string) Str::uuid();
        $data = [
            'event' => 'ORDER_REFUND_COMPLETED',
            'order_id' => (int) $order->id,
            'order_code' => $order->code,
            'name' => 'Hoàn tiền thành công',
            'message' => "Đơn {$order->code} đã được hoàn tiền thành công qua VNPay Sandbox.",
            'cta_text' => 'Xem đơn hàng',
            'url' => '/tai-khoan/don-hang/'.$order->id,
        ];
        $createdAt = now();
        $inserted = DB::table('notifications')->insertOrIgnore([
            'id' => $id,
            'type' => 'customer.order',
            'notifiable_type' => User::class,
            'notifiable_id' => $order->customer_id,
            'data' => json_encode($data, JSON_THROW_ON_ERROR),
            'deduplication_key' => 'ORDER_REFUND_COMPLETED:'.$order->id.':'.$order->customer_id,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        if ($inserted) {
            CustomerOrderNotificationCreated::dispatch((int) $order->customer_id, [
                'id' => $id,
                'data' => $data,
                'read_at' => null,
                'created_at' => $createdAt->toIso8601String(),
            ]);
        }
    }
}
