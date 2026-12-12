<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\InventoryConsumptionService;
use App\Services\StaffOrderService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * StaffKitchenController — API cho khu vực BẾP.
 *
 * Endpoints (yêu cầu auth:sanctum + role KITCHEN/MANAGER):
 *  - GET    /api/staff/kitchen/items
 *  - PATCH  /api/staff/kitchen/items/{orderId}/{itemId}/status
 *  - POST   /api/staff/kitchen/orders/{orderId}/notify-shipper
 *    (bếp bấm "Thông báo shipper" khi tất cả món đã hoàn thành → order → READY_NOTIFY_SHIPPER)
 */
class StaffKitchenController extends Controller
{
    public function __construct(private readonly StaffOrderService $service)
    {
    }

    public function history(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $timezone = 'Asia/Ho_Chi_Minh';
        $from = CarbonImmutable::parse($data['from'], $timezone)->startOfDay()->setTimezone(config('app.timezone'));
        $until = CarbonImmutable::parse($data['to'], $timezone)->addDay()->startOfDay()->setTimezone(config('app.timezone'));

        // Món xác nhận xong trực tiếp không có started_at; dùng ready_at làm mốc.
        $items = OrderItem::query()
            ->whereHas('menuItem.category', fn ($q) => $q->whereIn('slug', ['mi-cay-han-quoc', 'mon-phu']))
            ->whereRaw('COALESCE(started_at, ready_at) >= ?', [$from])
            ->whereRaw('COALESCE(started_at, ready_at) < ?', [$until]);

        $totals = (clone $items)->selectRaw('COUNT(DISTINCT order_id) AS total_orders, COALESCE(SUM(quantity), 0) AS total_quantity')
            ->selectRaw("COALESCE(SUM(CASE WHEN status IN ('READY', 'SERVED') THEN quantity ELSE 0 END), 0) AS completed_quantity")
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'PREPARING' THEN quantity ELSE 0 END), 0) AS preparing_quantity")
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'CANCELLED' THEN quantity ELSE 0 END), 0) AS cancelled_quantity")
            ->first();

        // Lấy lượng thực xuất (gồm topping, hao hụt), trừ mọi lần hoàn của các món trong kỳ.
        // Không tính lại bằng công thức hiện tại và không cộng các phiếu xuất kho thủ công.
        $ingredients = DB::table('inventory_transactions as tx')
            ->join('ingredients as i', 'i.id', '=', 'tx.ingredient_id')
            ->whereIn('tx.reference_id', (clone $items)->select('order_items.id'))
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('tx.reference_type', 'order_item')->where('tx.type', 'EXPORT'))
                ->orWhere(fn ($q) => $q->where('tx.reference_type', 'order_item_restore')->where('tx.type', 'ADJUSTMENT')))
            ->select('i.id as ingredient_id', 'i.code', 'i.name', 'i.unit')
            ->selectRaw('-SUM(tx.quantity) AS used_quantity')
            ->groupBy('i.id', 'i.code', 'i.name', 'i.unit')
            ->havingRaw('-SUM(tx.quantity) > 0')
            ->orderBy('i.name')
            ->get()
            ->map(fn ($ingredient) => [
                'ingredient_id' => (int) $ingredient->ingredient_id,
                'code' => $ingredient->code,
                'name' => $ingredient->name,
                'unit' => $ingredient->unit,
                'used_quantity' => (float) $ingredient->used_quantity,
            ]);

        $history = (clone $items)->with(['order.tableSession.table', 'toppings.topping'])
            ->orderByRaw('COALESCE(started_at, ready_at) DESC')->orderByDesc('id')->paginate(20);

        return response()->json(['success' => true, 'data' => [
            'period' => ['from' => $data['from'], 'to' => $data['to'], 'timezone' => $timezone],
            'summary' => [
                'total_orders' => (int) $totals->total_orders,
                'total_quantity' => (int) $totals->total_quantity,
                'completed_quantity' => (int) $totals->completed_quantity,
                'preparing_quantity' => (int) $totals->preparing_quantity,
                'cancelled_quantity' => (int) $totals->cancelled_quantity,
                'ingredient_count' => $ingredients->count(),
            ],
            'ingredients' => $ingredients->values(),
            'history' => [
                'data' => $history->getCollection()->map(fn (OrderItem $item) => [
                    'id' => (int) $item->id,
                    'item_name' => $item->item_name,
                    'quantity' => (int) $item->quantity,
                    'status' => $item->status,
                    'started_at' => $item->started_at?->toIso8601String(),
                    'ready_at' => $item->ready_at?->toIso8601String(),
                    'order' => [
                        'code' => $item->order->code,
                        'order_type' => $item->order->order_type,
                        'table_code' => $item->order->tableSession?->table?->code,
                    ],
                    'toppings' => $item->toppings->map(fn ($topping) => [
                        'name' => $topping->topping?->name,
                        'quantity' => (int) $topping->quantity,
                    ])->values(),
                ])->values(),
                'current_page' => $history->currentPage(),
                'last_page' => $history->lastPage(),
                'total' => $history->total(),
            ],
        ]]);
    }

    /**
     * GET /api/staff/kitchen/items?status=PENDING,PREPARING,READY
     * Trả về danh sách order_items theo status (dùng cho bếp xem queue).
     */
    public function items(Request $request): JsonResponse
    {
        $request->validate(['status' => ['sometimes', 'string']]);
        $statuses = $request->query('status', 'PENDING,PREPARING,READY');
        $statusArray = array_filter(
            array_map('trim', explode(',', $statuses)),
            fn ($s) => in_array($s, ['PENDING', 'PREPARING', 'READY'], true)
        );

        if (empty($statusArray)) {
            $statusArray = ['PENDING', 'PREPARING', 'READY'];
        }

        // Lấy order_items không bị huỷ, join order để lấy table_code
        $items = OrderItem::with(['order.tableSession.table', 'menuItem.category', 'toppings.topping'])
            ->whereHas('order', fn ($q) => $q->whereNotIn('status', ['COMPLETED', 'CANCELLED', 'DELIVERING'])
                ->where(fn ($q) => $q->whereIn('order_type', ['DINE_IN', 'COUNTER'])->orWhereNotNull('confirmed_at')))
            ->whereHas('menuItem.category', fn ($category) => $category->whereIn('slug', ['mi-cay-han-quoc', 'mon-phu']))
            ->whereIn('status', $statusArray)
            ->where('status', '!=', 'CANCELLED')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $invoiceCodes = DB::table('invoices')->whereIn('order_id', $items->pluck('order_id')->unique())
            ->orderBy('id')->pluck('code', 'order_id');
        $shortageMap = app(InventoryConsumptionService::class)->shortagesForItems($items->all());
        $result = $items->map(fn (OrderItem $i) => [
            'order' => [
                'id'            => (int) $i->order->id,
                'code'          => $i->order->code,
                'order_type'    => $i->order->order_type,
                'shipper_id'    => $i->order->shipper_id ? (int) $i->order->shipper_id : null,
                'invoice_code'  => $invoiceCodes[$i->order_id] ?? null,
                'table_code'    => $i->order->tableSession?->table?->code,
                'table_session_id' => $i->order->table_session_id ? (int) $i->order->table_session_id : null,
                'status'        => $i->order->status,
                'placed_at'     => $i->order->placed_at?->toIso8601String(),
            ],
            'item' => [
                'id'            => (int) $i->id,
                'menu_item_id'  => (int) $i->menu_item_id,
                'menu_item_name'=> $i->item_name,
                'category_slug' => $i->menuItem?->category?->slug,
                'menu_item_image'=> $i->menuItem?->image_url,
                'unit_price'    => (float) $i->unit_price,
                'quantity'      => (int) $i->quantity,
                'subtotal'      => (float) $i->subtotal,
                'note'          => $i->note,
                'spicy_level'   => $i->effective_spicy_level,
                'status'        => $i->status,
                'started_at'    => $i->started_at?->toIso8601String(),
                'ready_at'      => $i->ready_at?->toIso8601String(),
                'service_reminded_at' => $i->service_reminded_at?->toIso8601String(),
                'shortages'     => $shortageMap[(int) $i->id] ?? [],
                'toppings'      => $i->toppings->map(fn ($t) => [
                    'id'         => (int) $t->id,
                    'name'       => $t->topping?->name,
                    'unit_price' => (float) $t->unit_price,
                    'quantity'   => (int) $t->quantity,
                    'subtotal'   => (float) $t->subtotal,
                ])->values()->all(),
            ],
        ])->values()->all();

        return response()->json([
            'success' => true,
            'data'    => $result,
        ]);
    }

    /**
     * PATCH /api/staff/kitchen/items/{orderId}/{itemId}/status
     * Cập nhật trạng thái 1 món (bếp xác nhận bắt đầu / xong).
     *
     * Thiếu nguyên liệu từ các lô đủ điều kiện trả 409 và giữ trạng thái món.
     */
    public function updateStatus(Request $request, int $orderId, int $itemId): JsonResponse
    {
        $canManage = $request->user()->roles()->where('code', 'MANAGER')->exists();
        $data = $request->validate([
            'status' => ['required', 'string', $canManage ? 'in:PENDING,PREPARING,READY,SERVED,CANCELLED' : 'in:PENDING,PREPARING,READY,CANCELLED'],
            'reason' => ['required_if:status,CANCELLED', 'nullable', 'string', 'max:500'],
        ]);

        $result = $this->service->updateItemStatus(
            $orderId,
            $itemId,
            $data['status'],
            $data['reason'] ?? null,
            $request->user(),
        );

        return response()->json([
            'success'      => true,
            'data'         => $result['order'],
            'shortages'    => $result['shortages'],
            'request_code' => $result['request_code'],
        ]);
    }

    /**
     * POST /api/staff/kitchen/orders/{orderId}/notify-shipper
     * Bếp xác nhận tất cả món đã xong → chuyển order sang READY_NOTIFY_SHIPPER.
     * Manager/Cashier sẽ thấy đơn ở tab "Sẵn sàng giao" và bàn giao shipper.
     */
    public function notifyShipper(Request $request, int $orderId): JsonResponse
    {
        DB::transaction(function () use ($request, $orderId) {
            $order = Order::whereIn('order_type', ['ONLINE', 'TAKEAWAY'])
                ->lockForUpdate()->findOrFail($orderId);

            abort_unless($order->confirmed_at, 409, 'Đơn chưa được xác nhận.');
            abort_unless($order->status === 'READY', 409,
                'Chỉ bấm thông báo shipper khi tất cả món đã hoàn thành (trạng thái READY).');
            abort_unless(
                $order->items()->whereNotIn('status', ['READY'])->where('status', '!=', 'CANCELLED')->count() === 0,
                409, 'Còn món chưa hoàn thành, không thể thông báo shipper.'
            );

            $order->forceFill(['status' => 'READY_NOTIFY_SHIPPER'])->save();

            DB::table('order_events')->insert([
                'order_id'   => $order->id,
                'actor_id'   => $request->user()->id,
                'event'      => 'KITCHEN_NOTIFY_SHIPPER',
                'status'     => 'READY_NOTIFY_SHIPPER',
                'note'       => 'Bếp đã hoàn thành tất cả món và thông báo shipper.',
                'created_at' => now(),
            ]);
            app(\App\Services\StaffNotificationService::class)->kitchenReady($order);
        });

        return response()->json([
            'success' => true,
            'message' => 'Đã thông báo shipper. Đơn sẵn sàng để quản lý bàn giao.',
        ]);
    }
}
