<?php

namespace App\Services;

use App\Events\StaffNotificationCreated;
use App\Models\{Order, OrderItem, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StaffNotificationService
{
    public function orderCreated(Order $order): void
    {
        if ($order->order_type !== 'ONLINE') return;
        $this->sendRole($order, 'MANAGER', 'ONLINE_ORDER_CREATED', 'Bạn có đơn hàng trực tuyến mới', '/staff/manager/online-orders');
    }

    public function orderConfirmed(Order $order): void
    {
        if ($order->order_type !== 'ONLINE') return;
        if ($order->items()->whereHas('menuItem.category', fn ($category) => $category->whereIn('slug', ['mi-cay-han-quoc', 'mon-phu']))->exists()) {
            $this->sendRole($order, 'KITCHEN', 'ONLINE_ORDER_CONFIRMED', 'Bạn có đơn hàng trực tuyến mới', '/staff/kitchen/queue');
        }
        if ($order->shipper_id) {
            $this->shipperAssigned($order);
        }
    }

    public function shipperAssigned(Order $order, ?int $assignmentId = null): void
    {
        $message = "Bạn được phân công giao đơn {$order->code}.";
        if ($order->status === 'READY_NOTIFY_SHIPPER') {
            $message .= ' Bếp đã chuẩn bị xong, vui lòng đến nhà hàng lấy món.';
        }
        $this->send($order, (int) $order->shipper_id, 'SHIPPER_ASSIGNED', $message,
            '/staff/shipper', $assignmentId === null ? null : (string) $assignmentId);
    }

    public function assignmentNeedsManager(Order $order, User $shipper, string $reason, int $declineId): void
    {
        $this->sendRole($order, 'MANAGER', 'SHIPPER_ASSIGNMENT_NEEDS_MANAGER',
            "{$shipper->name} đã từ chối đơn {$order->code} với lý do “{$reason}”. Chưa tìm được shipper gần nhà hàng. Vui lòng phân công lại.",
            '/staff/manager/online-orders', (string) $declineId);
    }

    public function orderCancellationRequested(Order $order): void
    {
        $this->sendRole(
            $order,
            'MANAGER',
            'ORDER_CANCELLATION_REQUESTED',
            'Khách yêu cầu hủy đơn VNPay đã thanh toán',
            '/staff/manager/online-orders',
        );
    }

    public function deliveryIssueReported(Order $order): void
    {
        $this->sendRole($order, 'MANAGER', 'DELIVERY_ISSUE_REPORTED',
            "Đơn {$order->code} giao gặp sự cố: {$order->delivery_issue}. Cần chọn giao tiếp hoặc kết thúc giao thất bại.",
            '/staff/manager/online-orders', (string) now()->timestamp);
    }

    public function deliveryIssueResolved(Order $order, bool $retry): void
    {
        if (!$order->shipper_id) return;
        $this->send($order, (int) $order->shipper_id,
            $retry ? 'DELIVERY_RETRY' : 'DELIVERY_FAILED',
            $retry ? "Quản lý đã cho phép tiếp tục giao đơn {$order->code}."
                : "Đơn {$order->code} đã kết thúc giao thất bại. Vui lòng bàn giao lại hàng cho nhà hàng.",
            '/staff/shipper', (string) now()->timestamp);
    }

    public function deliveryReturned(Order $order): void
    {
        $this->sendRole($order, 'MANAGER', 'DELIVERY_RETURNED',
            "Shipper đã xác nhận bàn giao hàng của đơn {$order->code} về nhà hàng. Cần đối soát hàng và tiền với shipper.",
            '/staff/manager/online-orders');
    }

    public function kitchenReady(Order $order): void
    {
        if ($order->order_type !== 'ONLINE' || !$order->shipper_id) return;
        $this->send($order, (int) $order->shipper_id, 'KITCHEN_READY', 'Đơn hàng đã được chế biến xong, vui lòng đến lấy hàng', '/staff/shipper');
    }

    public function kitchenItemReadyForWaiter(Order $order, OrderItem $item): void
    {
        $tableCode = $order->tableSession?->table?->code;
        $location = $tableCode ? "bàn {$tableCode}" : "đơn {$order->code}";
        $message = "Món {$item->item_name} ×{$item->quantity} của {$location} đã sẵn sàng phục vụ.";
        $path = "/staff/waiter/orders/{$order->id}";
        if ($order->waiter_id) {
            $this->send($order, (int) $order->waiter_id, 'KITCHEN_ITEM_READY', $message, $path, (string) $item->id);
        } else {
            $this->sendRole($order, 'WAITER', 'KITCHEN_ITEM_READY', $message, $path, (string) $item->id);
        }
    }

    public function kitchenItemCancelledForShipper(Order $order, OrderItem $item): void
    {
        if ($order->order_type !== 'ONLINE' || !$order->shipper_id) return;

        $message = $order->status === 'CANCELLED'
            ? "Đơn {$order->code} đã bị hủy do hết món. Vui lòng kiểm tra đơn hàng."
            : "Món {$item->item_name} trong đơn {$order->code} đã bị hủy do hết món. Vui lòng kiểm tra đơn hàng đã cập nhật.";
        $this->send($order, (int) $order->shipper_id, 'KITCHEN_ITEM_CANCELLED', $message, '/staff/shipper', (string) $item->id);
    }

    private function sendRole(Order $order, string $role, string $type, string $message, string $path, ?string $itemKey = null): void
    {
        $ids = User::where('is_active', true)->whereHas('roles', fn ($q) => $q->where('code', $role))->pluck('id');
        foreach ($ids as $id) $this->send($order, (int) $id, $type, $message, $path, $itemKey);
    }

    private function send(Order $order, int $recipientId, string $type, string $message, string $path, ?string $itemKey = null): void
    {
        $id = (string) Str::uuid();
        $data = ['event' => $type, 'order_id' => $order->id, 'order_code' => $order->code,
            'message' => $message, 'url' => $path.'?order_id='.$order->id];
        $createdAt = now();
        $inserted = DB::table('notifications')->insertOrIgnore([
            'id' => $id, 'type' => 'staff.order', 'notifiable_type' => User::class,
            'notifiable_id' => $recipientId, 'data' => json_encode($data, JSON_THROW_ON_ERROR),
            'deduplication_key' => $type.':'.$order->id.($itemKey !== null ? ':'.$itemKey : '').':'.$recipientId,
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        if ($inserted) {
            StaffNotificationCreated::dispatch($recipientId, ['id' => $id, 'data' => $data,
                'read_at' => null, 'created_at' => $createdAt->toIso8601String()]);
        }
    }
}
