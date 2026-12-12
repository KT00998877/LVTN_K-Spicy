<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Đơn tại quầy do thu ngân tạo: không gắn bàn, không qua shipper.
 *
 * Flow: tạo đơn → thêm món → lập hoá đơn UNPAID → món vào bếp → thu tiền.
 * Không áp voucher/điểm; khách có thể được gắn theo số điện thoại để tích điểm.
 */
class CounterOrderService
{
    public function __construct(private readonly StaffOrderService $orders)
    {
    }

    /**
     * @param array{phone?: ?string, note?: ?string, items: array<int, array<string, mixed>>} $data
     */
    public function create(array $data, User $cashier): array
    {
        $requestId = $data['client_request_id'] ?? null;
        if ($requestId) {
            // Cùng khoá đã tạo đơn trước đó → trả lại đơn cũ, không tạo trùng.
            $existing = Order::where('order_type', 'COUNTER')
                ->where('client_request_id', $requestId)
                ->first();
            if ($existing) {
                return $this->resultFor($existing);
            }
        }

        try {
            return DB::transaction(function () use ($data, $cashier, $requestId) {
                if ($requestId) {
                    $duplicate = Order::where('order_type', 'COUNTER')
                        ->where('client_request_id', $requestId)
                        ->lockForUpdate()
                        ->first();
                    if ($duplicate) {
                        return $this->resultFor($duplicate);
                    }
                }

                $customer = $this->findCustomer($data['phone'] ?? null);

                $order = Order::create([
                    'code'            => app(\App\Services\OrderCodeGenerator::class)->next(),
                    'customer_id'     => $customer?->id,
                    'waiter_id'       => $cashier->id,
                    'table_session_id' => null,
                    'order_type'      => 'COUNTER',
                    'client_request_id' => $requestId,
                    'recipient_name'  => $customer?->name,
                    'recipient_phone' => $customer?->phone ?? ($data['phone'] ?? null),
                    'subtotal'        => 0,
                    'discount_amount' => 0,
                    'total_amount'    => 0,
                    'note'            => $data['note'] ?? null,
                    'status'          => 'CONFIRMED',
                    'placed_at'       => now(),
                ]);
                $order->forceFill(['confirmed_at' => now()])->save();

                foreach ($data['items'] as $item) {
                    $this->orders->addItem($order->id, $item, $cashier);
                }

                // Đơn có thể chỉ gồm món không qua bếp (đồ uống) → vẫn cần tổng tiền.
                $order = Order::with('items')->lockForUpdate()->findOrFail($order->id);
                $activeItems = $order->items()->where('status', '!=', 'CANCELLED')->get();
                if ($activeItems->isEmpty() || (float) $order->total_amount <= 0) {
                    throw ValidationException::withMessages(['items' => ['Đơn cần ít nhất 1 món hợp lệ.']]);
                }
                // Món không qua bếp (đồ uống) hoàn tất ngay → đơn đã sẵn sàng thu tiền.
                if ($activeItems->every(fn ($item) => in_array($item->status, ['READY', 'SERVED'], true))) {
                    $order->update(['status' => 'READY']);
                }

                $now = now();
                $invoiceId = DB::table('invoices')->insertGetId([
                    'code'            => 'HD-'.$now->format('Ymd').'-'.str_pad((string) $order->id, 6, '0', STR_PAD_LEFT),
                    'order_id'        => $order->id,
                    'customer_id'     => $order->customer_id,
                    'cashier_id'      => $cashier->id,
                    'subtotal'        => $order->subtotal,
                    'discount_amount' => $order->discount_amount,
                    'total_amount'    => $order->total_amount,
                    'paid_amount'     => 0,
                    'status'          => 'UNPAID',
                    'issued_at'       => $now,
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ]);

                // Báo realtime cho màn hình thu ngân / bếp / quản lí.
                \App\Events\StaffOrderUpdated::dispatch((int) $order->id, null);

                return [
                    'order'   => $this->orders->formatOrderDetail($order->fresh()->load(['items.toppings.topping', 'customer'])),
                    'invoice' => DB::table('invoices')->find($invoiceId),
                    'customer' => $customer ? [
                        'id' => (int) $customer->id,
                        'name' => $customer->name,
                        'phone' => $customer->phone,
                        'loyalty_points' => (int) $customer->loyalty_points,
                    ] : null,
                ];
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            // Hai request đồng thời cùng khoá: request thứ hai nhận lại đơn đã tạo.
            $existing = $requestId ? Order::where('client_request_id', $requestId)->first() : null;
            if ($existing) {
                return $this->resultFor($existing);
            }
            throw $e;
        }
    }

    private function resultFor(Order $order): array
    {
        $order->load(['items.toppings.topping', 'customer']);

        return [
            'order'   => $this->orders->formatOrderDetail($order),
            'invoice' => DB::table('invoices')->where('order_id', $order->id)->latest('id')->first(),
            'customer' => $order->customer ? [
                'id' => (int) $order->customer->id,
                'name' => $order->customer->name,
                'phone' => $order->customer->phone,
                'loyalty_points' => (int) $order->customer->loyalty_points,
            ] : null,
        ];
    }

    /** Tìm khách theo số điện thoại cho ô tích điểm của thu ngân. */
    public function lookupCustomer(?string $phone): ?array
    {
        $customer = $this->findCustomer($phone);
        if (!$customer) {
            return null;
        }

        return [
            'id' => (int) $customer->id,
            'name' => $customer->name,
            'phone' => $customer->phone,
            'loyalty_points' => (int) $customer->loyalty_points,
            'tier_name' => $customer->tier?->name,
        ];
    }

    private function findCustomer(?string $phone): ?User
    {
        $phone = trim((string) $phone);
        if ($phone === '') {
            return null;
        }

        return User::with('tier')
            ->whereHas('roles', fn ($q) => $q->where('code', 'CUSTOMER'))
            ->where('phone', $phone)
            ->first();
    }
}
