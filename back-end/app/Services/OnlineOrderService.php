<?php

namespace App\Services;

use App\Events\StaffOrderUpdated;
use App\Models\{Order, OrderCancellationRequest, Payment, User};
use App\Services\Payment\PayPalService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * OnlineOrderService — quản lý đơn giao hàng và các đơn mang đi đã tạo trước đây.
 *
 * Luồng trạng thái:
 *   PENDING
 *     → confirm() → CONFIRMED
 *         → PREPARING (bếp nấu)
 *             → READY (bếp xong 1 món)
 *                 → READY_NOTIFY_SHIPPER (tự động khi tất cả món sẵn sàng)
 *                     → handover() → DELIVERING (manager/cashier bàn giao shipper)
 *                         → pickedUp() → DELIVERING (shipper xác nhận đã lấy)
 *                             → arrived() → DELIVERING (shipper xác nhận đã tới)
 *                                 → delivered() → DELIVERED (shipper xác nhận giao xong —
 *                                                       CHỜ khách xác nhận để tích điểm)
 *                                     → customerConfirmReceipt() → COMPLETED + cộng điểm
 *
 * Điểm thưởng:
 *   - Chỉ cộng khi KHÁCH chủ động bấm "Tôi đã nhận hàng".
 *   - Sau 24 giờ: tự hoàn tất đơn chưa được khách xác nhận, không cộng điểm.
 *   - Quy tắc cộng: 1 điểm cho mỗi 10.000đ tổng đơn (làm tròn xuống, tối thiểu 1).
 *
 * Thanh toán:
 *   - ONLINE + COD: mặc định, hóa đơn UNPAID → shipper thu tiền → ghi nhận PAID
 *   - ONLINE + PREPAID: khách thanh toán online trước → hóa đơn PAID
 *   - TAKEAWAY: đơn cũ có thể hoàn tất với phương thức đã chọn
 */
class OnlineOrderService
{
    private const RECEIPT_CONFIRMATION_HOURS = 24;
    private const BEFORE_HANDOVER = ['CONFIRMED', 'PREPARING', 'READY', 'READY_NOTIFY_SHIPPER'];
    private const CUSTOMER_REFUSED_DELIVERY = 'Khách hàng từ chối nhận đơn.';

    /**
     * Quy tắc tích điểm khi khách xác nhận đã nhận hàng.
     * 1 điểm / 10.000đ tổng đơn (làm tròn xuống), tối thiểu 1 điểm nếu đơn > 0.
     * Cho phép cấu hình dễ qua override hàm.
     */
    public const POINTS_PER_VND = 10000;

    public static function calculatePoints(float $totalAmount): int
    {
        if ($totalAmount <= 0) return 0;
        return max(1, (int) floor($totalAmount / self::POINTS_PER_VND));
    }

    /* ------------------------------------------------------------------ */
    /* Presentation (serialization)                                        */
    /* ------------------------------------------------------------------ */

    public function presentation(Order $order): array
    {
        $invoice = DB::table('invoices')->where('order_id', $order->id)->first();
        $cancellation = $order->relationLoaded('cancellationRequest')
            ? $order->cancellationRequest
            : $order->cancellationRequest()->first();
        $refundPayment = $invoice && in_array($cancellation?->status, [
            OrderCancellationRequest::STATUS_PENDING, OrderCancellationRequest::STATUS_APPROVED,
        ], true) ? Payment::settledGateway()->where('invoice_id', $invoice->id)->first() : null;
        return [
            'recipient_name'   => $order->recipient_name,
            'recipient_phone' => $order->recipient_phone,
            'delivery_address'=> $order->delivery_address,
            'delivery_latitude' => $order->delivery_latitude,
            'delivery_longitude' => $order->delivery_longitude,
            'delivery_distance_km' => $order->delivery_distance_km,
            'points_redeemed' => (int) $order->points_redeemed,
            'shipping_fee'    => (float) $order->shipping_fee,
            'cod_penalty_fee' => (int) ($order->cod_penalty_fee ?? 0),
            'delivery_cash_flow' => $order->order_type === 'ONLINE' && $order->status !== 'CANCELLED'
                ? app(ShipperEarningsService::class)->cashFlowFor($order) : null,
            'payment_method'  => $order->payment_method, // 'COD' | 'PREPAID'
            'confirmed_at'     => $order->confirmed_at,
            'handed_over_at'  => $order->handed_over_at,
            'picked_up_at'    => $order->picked_up_at,
            'arrived_at'      => $order->arrived_at,
            'delivered_at'    => $order->delivered_at,
            'customer_received_at' => $order->customer_received_at,
            'shipper_id'      => $order->shipper_id,
            'shipper_accepted_at' => $order->shipper_accepted_at?->toIso8601String(),
            'shipper_arrived_restaurant_at' => $order->shipper_arrived_restaurant_at?->toIso8601String(),
            'shipper_name'    => $order->shipper_id ? User::whereKey($order->shipper_id)->value('name') : null,
            'delivery_issue'  => $order->delivery_issue,
            'delivery_issue_status' => $order->delivery_issue_status,
            'customer_refused_delivery' => (bool) $order->customer_refused_delivery,
            'delivery_returned_at' => $order->delivery_returned_at,
            'points_awarded'  => (int) ($order->points_awarded ?? 0),
            'delivery_rating' => $order->delivery_rating !== null ? (int) $order->delivery_rating : null,
            'delivery_comment' => $order->delivery_comment,
            'delivery_rated_at' => $order->delivery_rated_at?->toIso8601String(),
            'delivery_photos' => $order->relationLoaded('deliveryPhotos')
                ? $order->deliveryPhotos->map->publicData()->values()->all()
                : [],
            'payment' => $invoice ? [
                'invoice_id'   => $invoice->id,
                'invoice_code' => $invoice->code,
                'status'       => $invoice->status,
                'total'        => (float) $invoice->total_amount,
                'paid'         => (float) $invoice->paid_amount,
                'provider'     => $refundPayment?->provider ?? DB::table('payments')->where('invoice_id', $invoice->id)
                    ->whereIn('provider', ['vnpay', 'paypal'])->latest('id')->value('provider'),
                'is_simulated' => DB::table('payments')->where('invoice_id', $invoice->id)->where('is_simulated', true)->exists(),
            ] : null,
            'refund_pending' => $refundPayment !== null,
            'cancellation_request' => $cancellation ? [
                'status' => $cancellation->status,
                'reason' => $cancellation->reason,
                'requested_at' => $cancellation->requested_at?->toIso8601String(),
                'approved_at' => $cancellation->approved_at?->toIso8601String(),
                'refunded_at' => $cancellation->refunded_at?->toIso8601String(),
            ] : null,
            'can_request_cancellation' => $order->status === 'READY_NOTIFY_SHIPPER'
                && !$order->items()->whereHas('menuItem.category', fn ($category) => $category->whereIn('slug', ['mi-cay-han-quoc', 'mon-phu']))->exists(),
            'events' => DB::table('order_events')->where('order_id', $order->id)->orderBy('id')
                ->get(['event', 'status', 'note', 'created_at'])->all(),
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Invoice helpers                                                      */
    /* ------------------------------------------------------------------ */

    public function invoice(Order $order): object
    {
        $rows = DB::table('invoices')->where('order_id', $order->id)->lockForUpdate()->get();
        abort_unless($rows->count() === 1, 409, 'Đơn phải có đúng một hóa đơn.');
        $invoice = $rows->first();
        abort_unless(Money::minor($invoice->total_amount) === Money::minor($order->total_amount), 409,
            'Tổng hóa đơn không khớp đơn hàng. Cần đối soát trước khi tiếp tục.');
        return $invoice;
    }

    public function createInvoice(Order $order): void
    {
        if (DB::table('invoices')->where('order_id', $order->id)->exists()) return;
        DB::table('invoices')->insert([
            'code'         => 'HD-'.now()->format('Ymd').'-'.str_pad((string) $order->id, 6, '0', STR_PAD_LEFT),
            'order_id'     => $order->id,
            'customer_id'  => $order->customer_id,
            'subtotal'     => $order->subtotal,
            'discount_amount' => $order->discount_amount,
            'total_amount' => $order->total_amount,
            'status'       => 'UNPAID',
            'issued_at'    => now(),
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);
    }

    /** Caller holds order/invoice locks; fulfillment remains independent. */
    public function settleInvoice(Order $order, object $invoice): void
    {
        abort_unless(Money::minor($invoice->total_amount) === Money::minor($order->total_amount), 409);
        DB::table('invoices')->where('id', $invoice->id)->update([
            'paid_amount' => $invoice->total_amount, 'status' => 'PAID', 'paid_at' => now(), 'updated_at' => now(),
        ]);
        if ($order->status === 'CANCELLED' && $order->cancelled_by_user_id) {
            $this->queueRejectionRefund($order);
        } elseif ($order->status !== 'CANCELLED' && $order->cod_penalty_fee > 0 && $order->customer_id) {
            User::whereKey($order->customer_id)->where('cod_penalty_pending', true)
                ->update(['cod_penalty_pending' => false]);
        }
        StaffOrderUpdated::dispatch((int) $order->id, $order->shipper_id ? (int) $order->shipper_id : null);
    }

    public function event(Order $order, ?User $actor, string $event, ?string $note = null): int
    {
        return DB::table('order_events')->insertGetId([
            'order_id'   => $order->id,
            'actor_id'   => $actor?->id,
            'event'      => $event,
            'status'     => $order->status,
            'note'       => $note,
            'created_at' => now(),
        ]);
    }

    /* ------------------------------------------------------------------ */
    /* Thanh toán mô phỏng (chỉ dùng khi khách chọn PREPAID)              */
    /* ------------------------------------------------------------------ */

    public function simulatePayment(User $user, int $id): void
    {
        // DEMO fixtures only: never enable this path on a persistent database.
        $evaluation = app()->environment('testing')
            && config('evaluation.demo_payment_simulation', false) === true;
        if ($evaluation) {
            $connection = DB::connection();
            $evaluation = $connection->getDriverName() === 'sqlite'
                && $connection->getDatabaseName() === ':memory:';
        }
        abort_unless($evaluation, 410, 'Thanh toán mô phỏng đã ngừng. Vui lòng sử dụng VNPay hoặc COD.');

        DB::transaction(function () use ($user, $id) {
            $order = Order::whereKey($id)->where('customer_id', $user->id)
                ->whereIn('order_type', ['ONLINE', 'TAKEAWAY'])->lockForUpdate()->firstOrFail();
            abort_unless($order->payment_method === 'PREPAID' && $order->status === 'PENDING', 409,
                'DEMO requires an owned pending prepaid order.');
            $invoice = $this->invoice($order);
            $payments = DB::table('payments')->where('invoice_id', $invoice->id)->lockForUpdate()->get();
            abort_if($payments->contains(fn ($payment) => !$payment->is_simulated), 409,
                'DEMO cannot modify or coexist with real payment attempts.');
            if ($payments->isNotEmpty()) {
                abort_unless($payments->count() === 1 && $payments->first()->method === 'OTHER'
                    && $payments->first()->transaction_ref === 'EVAL-DEMO-'.$order->id
                    && $payments->first()->status === 'SUCCESS'
                    && Money::minor($payments->first()->amount) === Money::minor($invoice->total_amount)
                    && $invoice->status === 'PAID'
                    && Money::minor($invoice->paid_amount) === Money::minor($invoice->total_amount), 409);
                return;
            }
            abort_unless($invoice->status === 'UNPAID' && Money::minor($invoice->paid_amount) === 0, 409);
            DB::table('payments')->insert([
                'invoice_id' => $invoice->id, 'method' => 'OTHER', 'amount' => $invoice->total_amount,
                'transaction_ref' => 'EVAL-DEMO-'.$order->id, 'status' => 'SUCCESS', 'is_simulated' => true,
                'processed_by' => $user->id, 'processed_at' => now(),
                'note' => 'DEMO_ONLY: isolated evaluation; no external payment confirmation.',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->settleInvoice($order, $invoice);
            $this->event($order, $user, 'EVALUATION_DEMO_PAID', 'DEMO_ONLY; no gateway or real payment.');
        });
    }

    /* ------------------------------------------------------------------ */
    /* Xác nhận đơn (manager / cashier)                                   */
    /*   - PREPAID: cần hóa đơn PAID                                      */
    /*   - COD:    chỉ cần PENDING + thông tin đủ → đơn chuyển CONFIRMED   */
    /* ------------------------------------------------------------------ */

    public function confirm(?User $actor, int $id, ?int $shipperId = null): void
    {
        DB::transaction(function () use ($actor, $id, $shipperId) {
            $order = $this->lockDelivery($id);
            abort_if($order->cancellationRequest()->whereIn('status', [
                OrderCancellationRequest::STATUS_PENDING,
                OrderCancellationRequest::STATUS_APPROVED,
            ])->exists(), 409, 'Đơn đang trong quy trình hủy và hoàn tiền.');
            // A null actor is reserved for verified gateway settlement inside its transaction.
            abort_if($actor === null && $order->payment_method !== 'PREPAID', 409);
            if ($order->confirmed_at) {
                abort_if($order->order_type === 'ONLINE' && $shipperId !== null && $order->shipper_id !== $shipperId,
                    409, 'Đơn đã được duyệt với shipper khác.');
                return;
            }
            $automaticAssignment = false;
            if ($order->order_type === 'ONLINE') {
                if ($shipperId === null && !$order->shipper_id) {
                    $shipperId = app(ShipperDispatchService::class)->nearestAvailable()?->id;
                    abort_unless($shipperId !== null, 422,
                        'Chưa có shipper đang rảnh để tự phân công. Vui lòng chọn shipper thủ công.');
                    $automaticAssignment = true;
                }
                $shipperId ??= (int) $order->shipper_id;
                $this->validateShipper($shipperId);
            }
            abort_unless($order->status === 'PENDING', 409, 'Đơn không ở trạng thái chờ xác nhận.');

            // Validate recipient info theo loại
            if ($order->order_type === 'ONLINE') {
                abort_unless($order->recipient_name && $order->recipient_phone && $order->delivery_address,
                    422, 'Đơn ONLINE thiếu thông tin giao hàng.');
            } else {
                abort_unless($order->recipient_name && $order->recipient_phone,
                    422, 'Đơn MANG ĐI thiếu tên hoặc SĐT người nhận.');
            }

            // Nếu PREPAID → cần hóa đơn PAID; COD → không cần
            if ($order->payment_method === 'PREPAID') {
                $invoice = $this->invoice($order);
                abort_unless($invoice->status === 'PAID' && Money::minor($invoice->paid_amount) === Money::minor($invoice->total_amount),
                    409, 'Đơn chưa thanh toán. Vui lòng thanh toán trước khi xác nhận.');
            }

            $changes = ['status' => 'CONFIRMED', 'confirmed_at' => now(), 'confirmed_by' => $actor?->id];
            if ($order->order_type === 'ONLINE') {
                $changes['shipper_id'] = $shipperId;
                $changes['shipper_accepted_at'] = now();
            }
            $order->forceFill($changes)->save();
            $stockActor = $actor ?? User::findOrFail($order->customer_id);
            foreach ($order->items()->with('menuItem.category')->where('status', '!=', 'CANCELLED')->get() as $item) {
                app(NonKitchenItemService::class)->complete($item, $stockActor);
            }
            if (!$order->items()->where('status', 'PENDING')->exists()) {
                $order->forceFill(['status' => 'READY_NOTIFY_SHIPPER'])->save();
            }
            $this->event($order, $actor, 'CONFIRMED');
            if ($order->order_type === 'ONLINE') {
                if ($automaticAssignment) {
                    $this->event($order, null, 'SHIPPER_AUTO_ASSIGNED', 'Tự động phân công shipper #'.$shipperId);
                }
                $this->event($order, $actor, 'SHIPPER_ASSIGNED', 'Phân công shipper #'.$shipperId);
                app(StaffNotificationService::class)->orderConfirmed($order);
                if ($order->status === 'READY_NOTIFY_SHIPPER') {
                    app(StaffNotificationService::class)->kitchenReady($order);
                }
            }
        }, 3);
    }

    public function declineAssignment(User $shipper, int $id, string $reason): bool
    {
        return DB::transaction(function () use ($shipper, $id, $reason) {
            $order = $this->lockDeliveryForShipper($id, $shipper->id);
            $this->ensureAssignmentCanChange($order);

            $declineId = $this->event($order, $shipper, 'SHIPPER_ASSIGNMENT_DECLINED', $reason);
            $declinedShippers = DB::table('order_events')->where('order_id', $order->id)
                ->where('event', 'SHIPPER_ASSIGNMENT_DECLINED')->whereNotNull('actor_id')
                ->pluck('actor_id')->map(fn ($id) => (int) $id)->all();
            $replacement = app(ShipperDispatchService::class)->nearestAvailable($declinedShippers, (float) config('checkout.max_km'));
            $this->updateShipperAssignment($order, $replacement?->id);

            $notifications = app(StaffNotificationService::class);
            if ($replacement) {
                $assignmentId = $this->event($order, null, 'SHIPPER_AUTO_ASSIGNED', 'Tự động phân công lại cho shipper #'.$replacement->id);
                $notifications->shipperAssigned($order, $assignmentId);
                return true;
            }

            $notifications->assignmentNeedsManager($order, $shipper, $reason, $declineId);
            return false;
        }, 3);
    }

    public function assignShipper(User $manager, int $id, int $shipperId): void
    {
        DB::transaction(function () use ($manager, $id, $shipperId) {
            $order = $this->lockDelivery($id);
            $this->ensureAssignmentCanChange($order);
            abort_if($order->shipper_id !== null, 409, 'Đơn đã có shipper được phân công.');
            $this->validateShipper($shipperId);

            $this->updateShipperAssignment($order, $shipperId);
            $assignmentId = $this->event($order, $manager, 'SHIPPER_ASSIGNED', 'Phân công lại cho shipper #'.$shipperId);
            app(StaffNotificationService::class)->shipperAssigned($order, $assignmentId);
        }, 3);
    }

    private function ensureAssignmentCanChange(Order $order): void
    {
        abort_unless($order->order_type === 'ONLINE' && $order->confirmed_at
            && in_array($order->status, self::BEFORE_HANDOVER, true) && !$order->handed_over_at,
            409, 'Chỉ thay đổi phân công đối với đơn giao hàng chưa bàn giao.');
        abort_if($order->cancellationRequest()->whereIn('status', [
            OrderCancellationRequest::STATUS_PENDING, OrderCancellationRequest::STATUS_APPROVED,
        ])->exists(), 409, 'Đơn đang trong quy trình hủy và hoàn tiền.');
    }

    private function validateShipper(int $shipperId): void
    {
        abort_unless(User::whereKey($shipperId)->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query->where('code', 'SHIPPER'))->exists(),
            422, 'Shipper không hoạt động hoặc không hợp lệ.');
    }

    private function updateShipperAssignment(Order $order, ?int $shipperId): void
    {
        $order->forceFill([
            'shipper_id' => $shipperId,
            'shipper_accepted_at' => $shipperId === null ? null : now(),
            'shipper_arrived_restaurant_at' => null,
        ])->save();
    }

    /* ------------------------------------------------------------------ */
    /* Bàn giao cho shipper (manager / cashier)                             */
    /*   Chỉ bàn giao khi order.status = READY_NOTIFY_SHIPPER            */
    /*   (tất cả món đã sẵn sàng bàn giao)                             */
    /* ------------------------------------------------------------------ */

    public function handover(User $actor, int $id, int $shipperId): void
    {
        DB::transaction(function () use ($actor, $id, $shipperId) {
            $order = $this->lockDelivery($id);
            abort_unless($order->status === 'READY_NOTIFY_SHIPPER',
                409, 'Chỉ bàn giao khi bếp đã hoàn thành tất cả món và thông báo shipper.');
            abort_unless($order->confirmed_at, 409, 'Đơn chưa được xác nhận.');
            abort_unless($order->items()->exists()
                && !$order->items()->whereNotIn('status', ['READY'])->exists(),
                409, 'Còn món chưa hoàn thành.');
            abort_if($order->order_type === 'ONLINE' && (int) $order->shipper_id !== $shipperId,
                409, 'Vui lòng bàn giao cho shipper đã được phân công.');
            abort_if($order->order_type === 'ONLINE' && !$order->shipper_arrived_restaurant_at,
                409, 'Shipper cần xác nhận đã đến nhà hàng trước khi bàn giao.');
            User::where('is_active', true)->whereHas('roles', fn ($q) => $q->where('code', 'SHIPPER'))
                ->findOrFail($shipperId);
            $order->forceFill([
                'status'          => 'DELIVERING',
                'shipper_id'      => $shipperId,
                'handed_over_at'  => now(),
                'delivery_issue'  => null,
            ])->save();
            $this->event($order, $actor, 'HANDED_OVER',
                'Shipper #'.$shipperId.' ('.($order->order_type === 'TAKEAWAY' ? 'mang đi' : 'giao tận nơi').')');
        }, 3);
    }

    /* ------------------------------------------------------------------ */
    /* 3 bước của shipper                                                 */
    /* ------------------------------------------------------------------ */

    /**
     * Bước 1: Shipper xác nhận đã lấy món từ bếp.
     */
    public function pickedUp(User $shipper, int $id): void
    {
        DB::transaction(function () use ($shipper, $id) {
            $order = $this->lockDeliveryForShipper($id, $shipper->id);
            abort_unless($order->status === 'DELIVERING', 409, 'Đơn chưa được bàn giao.');
            abort_if($order->delivery_issue_status === 'OPEN', 409, 'Sự cố đang chờ quản lý xử lý.');
            abort_if($order->picked_up_at, 409, 'Shipper đã xác nhận lấy hàng rồi.');
            $order->forceFill(['picked_up_at' => now()])->save();
            $cashFlow = $order->order_type === 'ONLINE'
                ? app(ShipperEarningsService::class)->cashFlowFor($order) : null;
            $cashNote = $cashFlow === null ? '' : ($order->payment_method === 'COD'
                ? '; đã trả quán '.number_format($cashFlow['pay_to_restaurant']).'đ'
                : '; đã thu quán '.number_format($cashFlow['collect_from_restaurant']).'đ');
            $this->event($order, $shipper, 'PICKED_UP',
                ($order->order_type === 'TAKEAWAY' ? 'Shipper đã nhận hàng mang đi' : 'Shipper đã lấy hàng để giao').$cashNote);
        }, 3);
    }

    public function arrivedRestaurant(User $shipper, int $id): void
    {
        DB::transaction(function () use ($shipper, $id) {
            $order = $this->lockDeliveryForShipper($id, $shipper->id);
            abort_unless($order->order_type === 'ONLINE' && $order->status === 'READY_NOTIFY_SHIPPER', 409,
                'Chỉ xác nhận đến nhà hàng khi đơn đã sẵn sàng bàn giao.');
            if ($order->shipper_arrived_restaurant_at) return;

            $order->forceFill(['shipper_arrived_restaurant_at' => now()])->save();
            $this->event($order, $shipper, 'SHIPPER_ARRIVED_RESTAURANT', 'Shipper đã đến nhà hàng nhận đơn');
        }, 3);
    }

    /**
     * Bước 2: Shipper xác nhận đã tới điểm giao (chỉ ONLINE).
     */
    public function arrived(User $shipper, int $id): void
    {
        DB::transaction(function () use ($shipper, $id) {
            $order = $this->lockDeliveryForShipper($id, $shipper->id);
            abort_unless($order->status === 'DELIVERING', 409, 'Đơn chưa được bàn giao.');
            abort_if($order->delivery_issue_status === 'OPEN', 409, 'Sự cố đang chờ quản lý xử lý.');
            abort_if(!$order->picked_up_at, 409, 'Cần xác nhận đã lấy hàng trước.');
            abort_if($order->order_type !== 'ONLINE', 409, 'Bước này chỉ áp dụng cho đơn giao tận nơi.');
            abort_if($order->arrived_at, 409, 'Shipper đã xác nhận đã tới rồi.');
            $order->forceFill(['arrived_at' => now()])->save();
            $this->event($order, $shipper, 'ARRIVED', 'Shipper đã tới điểm giao');
        }, 3);
    }

    /**
     * Bước 3: Shipper xác nhận đã giao xong (giao tận nơi / khách đã nhận tại quán).
     *   - COD: ghi nhận thu tiền → hóa đơn chuyển PAID.
     *   - PREPAID: không cần xử lý thanh toán.
     *
     * Lưu ý: trạng thái chuyển sang **DELIVERED** (CHƯA COMPLETED).
     *   Đơn sẽ chính thức COMPLETED + cộng điểm khi khách bấm "Tôi đã nhận hàng"
     *   trong vòng 24 giờ. Sau thời hạn này hệ thống tự hoàn tất đơn.
     */
    public function delivered(User $shipper, int $id): void
    {
        DB::transaction(function () use ($shipper, $id) {
            $order = $this->lockDeliveryForShipper($id, $shipper->id);
            abort_unless($order->status === 'DELIVERING', 409, 'Đơn chưa được bàn giao để giao hàng.');
            abort_if($order->delivered_at, 409, 'Shipper đã xác nhận giao xong.');
            abort_if($order->delivery_issue_status === 'OPEN', 409, 'Sự cố đang chờ quản lý xử lý.');
            abort_if(!$order->picked_up_at, 409, 'Cần xác nhận đã lấy hàng trước.');
            abort_if($order->order_type === 'ONLINE' && !$order->arrived_at,
                409, 'Cần xác nhận đã tới điểm giao trước.');

            // COD: thu tiền mặt từ khách → ghi nhận thanh toán
            if ($order->payment_method === 'COD') {
                $invoice = $this->invoice($order);
                if ($invoice->status !== 'PAID') {
                    DB::table('payments')->insert([
                        'invoice_id'      => $invoice->id,
                        'method'          => 'CASH',
                        'amount'          => $invoice->total_amount,
                        'transaction_ref' => 'COD-'.$order->id.'-'.now()->format('His'),
                        'status'          => 'SUCCESS',
                        'is_simulated'    => false,
                        'processed_by'    => $shipper->id,
                        'processed_at'    => now(),
                        'note'            => 'Thu tiền mặt khi giao hàng (COD)',
                        'created_at'      => now(),
                        'updated_at'      => now(),
                    ]);
                    $this->settleInvoice($order, $invoice);
                    $this->event($order, $shipper, 'COD_COLLECTED', 'Shipper thu COD: '.number_format($invoice->total_amount).'đ');
                }
            }

            // Đánh dấu món đã bàn giao cho khách
            $order->items()->update(['status' => 'SERVED', 'served_at' => now()]);

            // Chuyển sang DELIVERED — chờ khách xác nhận để tích điểm.
            $order->forceFill([
                'status'       => 'DELIVERED',
                'delivered_at' => now(),
            ])->save();
            app(ShipperEarningsService::class)->record($order, $shipper);

            $this->event($order, $shipper, 'DELIVERED',
                $order->order_type === 'TAKEAWAY'
                    ? 'Khách đã nhận hàng mang đi (chờ xác nhận để tích điểm)'
                    : 'Đã giao tận nơi (chờ khách xác nhận để tích điểm)'
            );
        }, 3);
    }

    /**
     * Khách hàng xác nhận đã nhận được hàng → COMPLETED + tích điểm thưởng.
     *
     * Đây là bước cuối cùng của luồng giao hàng. Chỉ áp dụng khi:
     *  - Đơn thuộc customer hiện tại
     *  - Đơn đang ở trạng thái DELIVERED (shipper đã xác nhận giao xong)
     *  - Đơn thuộc loại ONLINE / TAKEAWAY (DINE_IN dùng waiter xác nhận tại bàn)
     *
     * Quy tắc tích điểm:
     *  - 1 điểm cho mỗi 10.000đ tổng đơn (làm tròn xuống), tối thiểu 1.
     *  - Ghi vào loyalty_point_ledger + cập nhật users.loyalty_points.
     *  - Idempotent: nếu đã xác nhận trước đó thì trả về OK, không cộng thêm điểm.
     */
    public function customerConfirmReceipt(User $customer, int $orderId): void
    {
        DB::transaction(function () use ($customer, $orderId) {
            $order = Order::whereIn('order_type', ['ONLINE', 'TAKEAWAY'])
                ->where('customer_id', $customer->id)
                ->lockForUpdate()
                ->findOrFail($orderId);

            abort_unless(in_array($order->status, ['DELIVERED', 'COMPLETED'], true),
                409, 'Đơn chưa được shipper xác nhận giao xong.');

            // Đã xác nhận rồi → idempotent, không cộng điểm lại.
            if ($order->status === 'COMPLETED' && $order->customer_received_at) {
                return;
            }

            $now = now();
            if ($order->delivered_at && $order->delivered_at->lte($now->copy()->subHours(self::RECEIPT_CONFIRMATION_HOURS))) {
                if ($order->status === 'DELIVERED') $this->autoCompleteReceipt($order);
                return;
            }
            $order->forceFill([
                'status'                => 'COMPLETED',
                'completed_at'          => $now,
                'customer_received_at'  => $now,
                'customer_received_by'  => $customer->id,
            ])->save();

            $this->event($order, $customer, 'CUSTOMER_RECEIVED', 'Khách xác nhận đã nhận hàng');

            // Tích điểm: 1 điểm / 10.000đ, tối thiểu 1. Có áp dụng hệ số nhân theo hạng.
            $basePoints = self::calculatePoints((float) $order->total_amount - (int) ($order->cod_penalty_fee ?? 0));
            if ($basePoints > 0) {
                $customer = User::whereKey($customer->id)->lockForUpdate()->firstOrFail();

                // Hệ số nhân theo hạng thành viên (loyalty_tiers.benefits.point_multiplier).
                // Đồng = x1, Bạc = x1.2, Vàng = x1.5, Kim Cương = x2.
                $tierService = app(\App\Services\LoyaltyTierService::class);
                $points = $tierService->applyPointMultiplier($customer, $basePoints);

                if ($points > 0) {
                    $newBalance = ((int) ($customer->loyalty_points ?? 0)) + $points;
                    $customer->forceFill(['loyalty_points' => $newBalance])->save();

                    DB::table('loyalty_point_ledger')->insert([
                        'user_id'        => $customer->id,
                        'order_id'       => $order->id,
                        'type'           => 'EARN',
                        'points'         => $points,
                        'balance_after'  => $newBalance,
                        'reason'         => $basePoints !== $points
                            ? sprintf('Tích điểm đơn #%s (%d → %d điểm, áp hệ số %s)',
                                $order->code, $basePoints, $points, $customer->tier?->name ?? 'Đồng')
                            : 'Tích điểm khi xác nhận đã nhận hàng đơn #'.$order->code,
                        'actor_id'       => $customer->id,
                        'created_at'     => $now,
                    ]);

                    $order->forceFill(['points_awarded' => $points])->save();
                    $this->event($order, $customer, 'POINTS_AWARDED',
                        "Cộng {$points} điểm thưởng (tổng điểm: {$newBalance}).");
                }

                // ---- Loyalty tier upgrade ----
                // Cộng dồn total_spent dựa trên SUBTOTAL (chưa ship, chưa voucher) — tức
                // là giá trị thực của đơn hàng, đã trừ discount. Phí ship là "vận chuyển",
                // không phải "chi tiêu cho món ăn" nên không tính vào hạng.
                $subtotal = (float) ($order->subtotal ?? 0);
                $discount = (float) ($order->discount_amount ?? 0);
                $spentNow = (int) max(0, round($subtotal - $discount));
                $tierService->recordSpend($customer, $spentNow);
                $newTier = $tierService->evaluateAndUpgrade($customer);
                if ($newTier !== null) {
                    $this->event($order, $customer, 'LOYALTY_TIER_UPGRADED',
                        sprintf('Chúc mừng! Bạn đã thăng hạng %s — tổng chi tiêu đạt %sđ.',
                            $newTier->name, number_format((int) $customer->total_spent)));
                }
            }
        }, 3);
    }

    public function completeExpiredReceipts(): void
    {
        $expired = Order::whereIn('order_type', ['ONLINE', 'TAKEAWAY'])
            ->where('status', 'DELIVERED')->whereNull('customer_received_at')
            ->where('delivered_at', '<=', now()->subHours(self::RECEIPT_CONFIRMATION_HOURS));

        (clone $expired)->select('id')->eachById(function (Order $candidate) use ($expired) {
            DB::transaction(function () use ($candidate, $expired) {
                $order = (clone $expired)->lockForUpdate()->find($candidate->id);
                if ($order) $this->autoCompleteReceipt($order);
            }, 3);
        });
    }

    private function autoCompleteReceipt(Order $order): void
    {
        $order->update(['status' => 'COMPLETED', 'completed_at' => now()]);
        $this->event($order, null, 'RECEIPT_AUTO_COMPLETED', 'Hệ thống tự hoàn tất đơn sau 24 giờ. Đơn không được cộng điểm.');
        StaffOrderUpdated::dispatch((int) $order->id, $order->shipper_id ? (int) $order->shipper_id : null);
        if ($order->customer_id) {
            \App\Events\CustomerOrderUpdated::dispatch((int) $order->customer_id, (int) $order->id);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Khách hàng tự huỷ đơn                                                */
    /* ------------------------------------------------------------------ */
    /**
     * Cho phép customer huỷ đơn ONLINE/TAKEAWAY của chính mình khi:
     *  - status = PENDING (nhà hàng chưa xác nhận)
     *  - PREPAID đang chờ xác minh qua cổng thanh toán → chờ kết quả giao dịch
     *  - PREPAID đã thu qua cổng thanh toán → tạo yêu cầu để quản lý duyệt
     *  - COD → huỷ thẳng
     *
     * Idempotent: nếu đã CANCELLED thì trả về OK.
     */
    public function customerCancel(User $customer, int $orderId, string $reason): void
    {
        DB::transaction(function () use ($customer, $orderId, $reason) {
            $order = Order::whereIn('order_type', ['ONLINE', 'TAKEAWAY'])
                ->where('customer_id', $customer->id)
                ->lockForUpdate()
                ->findOrFail($orderId);

            if ($order->status === 'CANCELLED') return;
            $readyWithoutKitchen = $order->status === 'READY_NOTIFY_SHIPPER'
                && !$order->items()->whereHas('menuItem.category', fn ($category) => $category->whereIn('slug', ['mi-cay-han-quoc', 'mon-phu']))->exists();
            abort_unless(in_array($order->status, ['PENDING', 'CONFIRMED'], true) || $readyWithoutKitchen, 409,
                'Đơn đang được xử lý. Vui lòng liên hệ quản lý để hủy đơn.');

            if ($order->status === 'CONFIRMED' || $readyWithoutKitchen) {
                $request = OrderCancellationRequest::firstOrCreate(
                    ['order_id' => $order->id],
                    [
                        'requested_by' => $customer->id,
                        'reason' => $reason,
                        'status' => OrderCancellationRequest::STATUS_PENDING,
                        'requested_at' => now(),
                    ],
                );
                if ($request->wasRecentlyCreated) {
                    $this->event($order, $customer, 'CANCEL_REQUESTED', '[Khách yêu cầu hủy] '.$reason);
                    app(StaffNotificationService::class)->orderCancellationRequested($order);
                }
                return;
            }

            $invoice = $this->invoice($order);

            // Nếu PREPAID → kiểm tra payment để xử lý tiền
            if ($order->payment_method === 'PREPAID' && $invoice) {
                abort_if(
                    DB::table('payments')->where('invoice_id', $invoice->id)
                        ->whereIn('provider', ['vnpay', 'paypal'])->where('status', 'PENDING')->exists(),
                    409,
                    'Giao dịch đang chờ xác minh. Vui lòng chờ hoặc liên hệ nhà hàng.'
                );
                $paidGateway = DB::table('payments')->where('invoice_id', $invoice->id)
                    ->whereIn('provider', ['vnpay', 'paypal'])
                    ->where('status', 'SUCCESS')
                    ->where('is_simulated', false)
                    ->exists();

                if ($paidGateway) {
                    $request = OrderCancellationRequest::firstOrCreate(
                        ['order_id' => $order->id],
                        [
                            'requested_by' => $customer->id,
                            'reason' => $reason,
                            'status' => OrderCancellationRequest::STATUS_PENDING,
                            'requested_at' => now(),
                        ],
                    );
                    if ($request->wasRecentlyCreated) {
                        $this->event($order, $customer, 'CANCEL_REQUESTED', '[Khách yêu cầu hủy] '.$reason);
                        app(StaffNotificationService::class)->orderCancellationRequested($order);
                    }
                    return;
                }

                abort_if(
                    DB::table('payments')->where('invoice_id', $invoice->id)
                        ->where('status', 'SUCCESS')
                        ->where('is_simulated', false)->exists(),
                    409,
                    'Phương thức thanh toán này cần nhà hàng hỗ trợ hủy riêng.'
                );
                // Đã SUCCESS nhưng là simulated (COD → PREPAID đổi) → refund
                DB::table('payments')->where('invoice_id', $invoice->id)
                    ->where('status', 'SUCCESS')->update([
                        'status' => 'REFUNDED',
                        'updated_at' => now(),
                    ]);
                DB::table('invoices')->where('id', $invoice->id)->update([
                    'status' => 'REFUNDED', 'paid_amount' => 0, 'updated_at' => now(),
                ]);
            }

            $order->items()->update([
                'status' => 'CANCELLED',
                'cancelled_by' => $customer->id,
                'cancellation_reason' => '[Khách huỷ] '.$reason,
            ]);
            $order->update([
                'status' => 'CANCELLED',
                'cancelled_by_user_id' => $customer->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ]);
            // Hoàn lại voucher + delivery voucher nếu có
            app(DeliveryPricingService::class)->refund($order);
            app(\App\Services\VoucherService::class)->refund($order);
            $this->event($order, $customer, 'CANCELLED', '[Khách huỷ] '.$reason);
            StaffOrderUpdated::dispatch((int) $order->id, null);
        }, 3);
    }

    public function approveCancellation(User $manager, int $orderId): void
    {
        DB::transaction(function () use ($manager, $orderId) {
            $order = $this->lockDelivery($orderId);
            $request = OrderCancellationRequest::where('order_id', $order->id)
                ->lockForUpdate()->firstOrFail();

            if (in_array($request->status, [
                OrderCancellationRequest::STATUS_APPROVED,
                OrderCancellationRequest::STATUS_REFUNDED,
            ], true)) return;

            abort_unless($request->status === OrderCancellationRequest::STATUS_PENDING, 409,
                'Yêu cầu hủy không còn chờ duyệt.');
            $readyWithoutKitchen = $order->status === 'READY_NOTIFY_SHIPPER'
                && !$order->items()->whereHas('menuItem.category', fn ($category) => $category->whereIn('slug', ['mi-cay-han-quoc', 'mon-phu']))->exists();
            abort_unless(in_array($order->status, ['PENDING', 'CONFIRMED'], true) || $readyWithoutKitchen, 409,
                'Đơn đã bắt đầu xử lý. Vui lòng liên hệ quản lý để hủy đơn.');

            foreach ($order->items()->whereNotNull('inventory_deducted_at')->get() as $item) {
                app(InventoryConsumptionService::class)->restoreForItem($item, $manager, 'Hủy đơn trước khi chế biến');
            }
            $order->items()->update([
                'status' => 'CANCELLED',
                'cancelled_by' => $manager->id,
                'cancellation_reason' => '[Quản lý duyệt yêu cầu khách] '.$request->reason,
            ]);
            $order->update([
                'status' => 'CANCELLED',
                'cancelled_by_user_id' => $manager->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $request->reason,
            ]);
            $invoice = $this->invoice($order);
            $needsRefund = $order->payment_method === 'PREPAID' && DB::table('payments')
                ->where('invoice_id', $invoice->id)->whereIn('provider', ['vnpay', 'paypal'])
                ->where('status', 'SUCCESS')->where('is_simulated', false)->exists();
            if (!$needsRefund && $order->payment_method === 'PREPAID') {
                DB::table('payments')->where('invoice_id', $invoice->id)->where('status', 'SUCCESS')
                    ->update(['status' => 'REFUNDED', 'updated_at' => now()]);
                DB::table('invoices')->where('id', $invoice->id)
                    ->update(['status' => 'REFUNDED', 'paid_amount' => 0, 'updated_at' => now()]);
            }
            $request->update([
                'status' => OrderCancellationRequest::STATUS_APPROVED,
                'approved_by' => $manager->id,
                'approved_at' => now(),
            ]);

            app(DeliveryPricingService::class)->refund($order);
            app(\App\Services\VoucherService::class)->refund($order);
            $this->event($order, $manager, 'CANCEL_APPROVED', '[Quản lý duyệt hủy] '.$request->reason);
            StaffOrderUpdated::dispatch((int) $order->id, $order->shipper_id ? (int) $order->shipper_id : null);
            if ($needsRefund) app(CustomerOrderNotificationService::class)->refundPending($order);
        }, 3);
    }

    public function confirmSandboxRefund(User $manager, int $orderId): void
    {
        DB::transaction(function () use ($manager, $orderId) {
            $order = $this->lockDelivery($orderId);
            $request = OrderCancellationRequest::where('order_id', $order->id)
                ->lockForUpdate()->firstOrFail();

            if ($request->status === OrderCancellationRequest::STATUS_REFUNDED) return;
            abort_unless($request->status === OrderCancellationRequest::STATUS_APPROVED, 409,
                'Yêu cầu hủy phải được duyệt trước khi xác nhận hoàn tiền.');
            abort_unless($order->status === 'CANCELLED', 409, 'Đơn chưa được hủy.');

            $invoice = $this->invoice($order);
            $payment = Payment::settledGateway()->where('invoice_id', $invoice->id)->lockForUpdate()->first();
            abort_unless($payment, 409, 'Không tìm thấy giao dịch đã thanh toán để hoàn tiền.');
            if ($payment->provider === 'paypal') app(PayPalService::class)->refund($payment);
            $gateway = $payment->provider === 'paypal' ? 'PayPal Sandbox' : 'VNPay Sandbox';

            DB::table('payments')->where('id', $payment->id)->update([
                'status' => 'REFUNDED',
                'note' => $gateway.' - quản lý xác nhận đã hoàn tiền.',
                'updated_at' => now(),
            ]);
            DB::table('invoices')->where('id', $invoice->id)->update([
                'status' => 'REFUNDED',
                'paid_amount' => 0,
                'updated_at' => now(),
            ]);
            $request->update([
                'status' => OrderCancellationRequest::STATUS_REFUNDED,
                'refunded_by' => $manager->id,
                'refunded_at' => now(),
            ]);

            $this->event($order, $manager, 'REFUND_CONFIRMED', 'Đã xác nhận hoàn tiền '.$gateway.'.');
            StaffOrderUpdated::dispatch((int) $order->id, null);
            app(CustomerOrderNotificationService::class)->refundCompleted($order);
        }, 3);
    }

    /* ------------------------------------------------------------------ */
    /* Sự cố & từ chối                                                     */
    /* ------------------------------------------------------------------ */

    public function deliveryIssue(User $shipper, int $id, string $reason): void
    {
        DB::transaction(function () use ($shipper, $id, $reason) {
            $order = $this->lockDeliveryForShipper($id, $shipper->id);
            abort_unless($order->status === 'DELIVERING', 409, 'Đơn không đang giao.');
            abort_if($order->delivery_issue_status === 'OPEN', 409, 'Sự cố đã được báo cáo và đang chờ quản lý xử lý.');
            abort_if($order->order_type === 'ONLINE' && !$order->arrived_at,
                409, 'Cần xác nhận đã tới điểm giao trước khi báo cáo sự cố.');
            $order->forceFill(['delivery_issue' => $reason, 'delivery_issue_status' => 'OPEN'])->save();
            $this->event($order, $shipper, 'DELIVERY_ISSUE', $reason);
            StaffOrderUpdated::dispatch((int) $order->id, (int) $shipper->id);
            if ($order->customer_id) \App\Events\CustomerOrderUpdated::dispatch((int) $order->customer_id, (int) $order->id);
            app(StaffNotificationService::class)->deliveryIssueReported($order);
        });
    }

    public function resolveDeliveryIssue(User $manager, int $id, string $action): void
    {
        abort_unless(in_array($action, ['RETRY', 'FAIL', 'FAIL_CUSTOMER_REFUSED'], true), 422, 'Cách xử lý không hợp lệ.');
        DB::transaction(function () use ($manager, $id, $action) {
            $order = $this->lockDelivery($id);
            abort_unless($order->status === 'DELIVERING'
                && $order->delivery_issue_status === 'OPEN', 409, 'Đơn không có sự cố đang chờ xử lý.');
            abort_if($order->cancellationRequest()->where('status', OrderCancellationRequest::STATUS_PENDING)->exists(),
                409, 'Đơn đang có yêu cầu hủy của khách. Cần xử lý yêu cầu đó trước.');

            if ($action === 'RETRY') {
                $order->forceFill(['delivery_issue_status' => 'RESOLVED'])->save();
                StaffOrderUpdated::dispatch((int) $order->id, $order->shipper_id ? (int) $order->shipper_id : null);
                $this->event($order, $manager, 'DELIVERY_RETRY', 'Quản lý cho phép tiếp tục giao hàng.');
                if ($order->customer_id) \App\Events\CustomerOrderUpdated::dispatch((int) $order->customer_id, (int) $order->id);
                app(StaffNotificationService::class)->deliveryIssueResolved($order, true);
                return;
            }

            $confirmedCodRefusal = $action === 'FAIL_CUSTOMER_REFUSED';
            abort_if($confirmedCodRefusal && ($order->order_type !== 'ONLINE' || $order->payment_method !== 'COD' || !$order->customer_id),
                422, 'Chỉ xác nhận khóa COD cho đơn giao hàng COD có tài khoản khách hàng.');
            $issue = $confirmedCodRefusal ? self::CUSTOMER_REFUSED_DELIVERY : $order->delivery_issue;
            $customerRefused = $issue === self::CUSTOMER_REFUSED_DELIVERY;

            $invoice = $this->invoice($order);
            abort_if(DB::table('payments')->where('invoice_id', $invoice->id)
                ->whereIn('provider', ['vnpay', 'paypal'])->where('status', 'PENDING')->exists(), 409,
                'Giao dịch đang chờ xác minh. Chưa thể kết thúc đơn.');
            $realPayment = DB::table('payments')->where('invoice_id', $invoice->id)
                ->where('status', 'SUCCESS')->where('is_simulated', false)->exists();
            if (!$realPayment && !$customerRefused) {
                $paid = DB::table('payments')->where('invoice_id', $invoice->id)
                    ->where('status', 'SUCCESS')->exists();
                DB::table('payments')->where('invoice_id', $invoice->id)->where('status', 'SUCCESS')
                    ->update(['status' => 'REFUNDED', 'updated_at' => now()]);
                DB::table('invoices')->where('id', $invoice->id)->update([
                    'status' => $paid ? 'REFUNDED' : 'FAILED', 'paid_amount' => 0, 'updated_at' => now(),
                ]);
            } elseif (!$customerRefused) {
                abort_unless($order->payment_method === 'PREPAID' &&
                    DB::table('payments')->where('invoice_id', $invoice->id)->whereIn('provider', ['vnpay', 'paypal'])
                        ->where('status', 'SUCCESS')->where('is_simulated', false)->exists(), 409,
                    'Đơn có thanh toán thực cần đối soát thủ công trước khi kết thúc.');
                OrderCancellationRequest::updateOrCreate(['order_id' => $order->id], [
                    'requested_by' => $manager->id,
                    'reason' => mb_substr('[Giao thất bại] '.$issue, 0, 500),
                    'status' => OrderCancellationRequest::STATUS_APPROVED,
                    'requested_at' => now(),
                    'approved_by' => $manager->id,
                    'approved_at' => now(),
                ]);
            }

            $reason = '[Giao thất bại] '.$issue;
            $order->items()->update(['status' => 'CANCELLED', 'cancelled_by' => $manager->id,
                'cancellation_reason' => $reason]);
            $order->forceFill([
                'status' => 'CANCELLED', 'delivery_issue_status' => 'FAILED', 'delivery_issue' => $issue,
                'customer_refused_delivery' => $customerRefused,
                'cancelled_by_user_id' => $manager->id, 'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ])->save();
            if ($customerRefused && $order->payment_method === 'COD') {
                if ($order->customer_id) {
                    $customer = User::whereKey($order->customer_id)->lockForUpdate()->firstOrFail();
                    $points = min((int) $customer->loyalty_points, app(LoyaltyTierService::class)
                        ->applyPointMultiplier($customer, self::calculatePoints((float) $order->total_amount)));
                    $customer->forceFill(['cod_blocked' => true, 'cod_penalty_pending' => true,
                        'loyalty_points' => (int) $customer->loyalty_points - $points])->save();
                    if ($points > 0) {
                        DB::table('loyalty_point_ledger')->insert([
                            'user_id' => $customer->id, 'order_id' => $order->id,
                            'type' => 'ADJUST', 'points' => -$points,
                            'balance_after' => (int) $customer->loyalty_points,
                            'reason' => 'Trừ điểm do từ chối nhận đơn #'.$order->code,
                            'actor_id' => $manager->id, 'created_at' => now(),
                        ]);
                    }
                }
            } else {
                app(DeliveryPricingService::class)->refund($order);
                app(\App\Services\VoucherService::class)->refund($order);
            }
            $this->event($order, $manager, 'DELIVERY_FAILED', $reason);
            StaffOrderUpdated::dispatch((int) $order->id, $order->shipper_id ? (int) $order->shipper_id : null);
            app(CustomerOrderNotificationService::class)->deliveryFailed($order, $realPayment && !$customerRefused, $customerRefused);
            app(StaffNotificationService::class)->deliveryIssueResolved($order, false);
        }, 3);
    }

    public function confirmDeliveryReturn(User $shipper, int $id): void
    {
        DB::transaction(function () use ($shipper, $id) {
            $order = $this->lockDeliveryForShipper($id, $shipper->id);
            abort_unless($order->status === 'CANCELLED' && $order->delivery_issue_status === 'FAILED',
                409, 'Đơn chưa được kết thúc giao thất bại.');
            abort_unless($order->picked_up_at, 409, 'Đơn chưa được shipper lấy hàng nên không cần xác nhận trả hàng.');
            if ($order->delivery_returned_at) return;
            $order->forceFill(['delivery_returned_at' => now()])->save();
            $this->event($order, $shipper, 'DELIVERY_RETURNED', 'Shipper đã bàn giao hàng giao thất bại về nhà hàng.');
            app(StaffNotificationService::class)->deliveryReturned($order);
        }, 3);
    }

    public function reject(User $actor, int $id, string $reason): void
    {
        DB::transaction(function () use ($actor, $id, $reason) {
            $order = $this->lockDelivery($id);
            if ($order->status === 'CANCELLED') return;
            abort_if($order->cancellationRequest()->whereIn('status', [
                OrderCancellationRequest::STATUS_PENDING,
                OrderCancellationRequest::STATUS_APPROVED,
            ])->exists(), 409, 'Đơn đang trong quy trình hủy và hoàn tiền.');
            abort_unless($order->status === 'PENDING', 409, 'Chỉ từ chối đơn chưa xác nhận.');
            $invoice = $this->invoice($order);
            $payments = DB::table('payments')->where('invoice_id', $invoice->id);
            $successful = (clone $payments)->where('status', 'SUCCESS')->get();
            $realPayments = $successful->reject(fn ($payment) => $payment->is_simulated);
            abort_if($realPayments->count() > 1 || $realPayments->contains(fn ($payment) =>
                !in_array($payment->provider, ['vnpay', 'paypal'], true)), 409,
                'Đơn có tiền thực cần quy trình hoàn tiền riêng.');
            (clone $payments)->where('status', 'SUCCESS')->where('is_simulated', true)
                ->update(['status' => 'REFUNDED', 'updated_at' => now()]);
            // Keep the invoice open for reconciliation if a gateway may still report a payment.
            if ($realPayments->isEmpty() && !$payments->whereIn('provider', ['vnpay', 'paypal'])->where('status', 'PENDING')->exists()) {
                DB::table('invoices')->where('id', $invoice->id)->update([
                    'status' => $successful->isEmpty() ? 'FAILED' : 'REFUNDED',
                    'paid_amount' => 0,
                    'updated_at' => now(),
                ]);
            }
            $order->items()->update(['status' => 'CANCELLED', 'cancelled_by' => $actor->id, 'cancellation_reason' => $reason]);
            $order->update([
                'status' => 'CANCELLED',
                'cancelled_by_user_id' => $actor->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ]);
            if ($realPayments->isNotEmpty()) $this->queueRejectionRefund($order);
            app(DeliveryPricingService::class)->refund($order);
            app(\App\Services\VoucherService::class)->refund($order);
            $this->event($order, $actor, 'REJECTED', $reason);
            StaffOrderUpdated::dispatch((int) $order->id, null);
        }, 3);
    }

    /* ------------------------------------------------------------------ */
    /* Private helpers                                                     */
    /* ------------------------------------------------------------------ */

    private function queueRejectionRefund(Order $order): void
    {
        $request = OrderCancellationRequest::firstOrCreate(['order_id' => $order->id], [
            'requested_by' => $order->cancelled_by_user_id,
            'reason' => $order->cancellation_reason,
            'status' => OrderCancellationRequest::STATUS_APPROVED,
            'requested_at' => $order->cancelled_at,
            'approved_by' => $order->cancelled_by_user_id,
            'approved_at' => $order->cancelled_at,
        ]);
        if ($request->wasRecentlyCreated) app(CustomerOrderNotificationService::class)->refundPending($order);
    }

    /**
     * Khóa đơn ONLINE / TAKEAWAY (dùng cho thao tác của manager/cashier/khách).
     */
    private function lockDelivery(int $id, ?int $customerId = null): Order
    {
        $q = Order::whereIn('order_type', ['ONLINE', 'TAKEAWAY'])->lockForUpdate();
        if ($customerId !== null) $q->where('customer_id', $customerId);
        return $q->findOrFail($id);
    }

    /**
     * Khóa đơn cho shipper (dùng cho pickedUp / arrived / delivered).
     * Shipper chỉ thấy đơn mình được bàn giao.
     */
    private function lockDeliveryForShipper(int $id, int $shipperId): Order
    {
        return Order::whereIn('order_type', ['ONLINE', 'TAKEAWAY'])
            ->where('shipper_id', $shipperId)
            ->lockForUpdate()
            ->findOrFail($id);
    }
}
