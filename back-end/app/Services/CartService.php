<?php

namespace App\Services;

use App\Enums\Channel;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CartItemTopping;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemTopping;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CartService — xử lý toàn bộ logic giỏ hàng.
 *
 * Mỗi user chỉ có 1 cart (unique trên user_id).
 * Topping là menu_items có category slug = 'topping-them'.
 *
 * Quy tắc BR:
 *  - BR03: món không available không được thêm vào cart.
 *  - BR02: cart phải có ít nhất 1 item để checkout.
 */
class CartService
{
    /**
     * Lấy cart của user (tạo mới nếu chưa có).
     */
    public function getOrCreateCart(User $user): Cart
    {
        return DB::transaction(fn () => $this->lockCart($user));
    }

    /** Acquire inside a transaction before any cart read/write. */
    public function lockCart(User $user): Cart
    {
        // The parent row also serializes creation when this user has no cart yet.
        User::whereKey($user->id)->lockForUpdate()->firstOrFail();
        return Cart::where('user_id', $user->id)->lockForUpdate()->first()
            ?? Cart::create(['user_id' => $user->id]);
    }

    public function formatCart(Cart $cart): array
    {
        // Current reads are important under MySQL REPEATABLE READ after waiting for a lock.
        $cart->load([
            'items' => fn ($q) => $q->lockForUpdate(),
            'items.menuItem.category',
            'items.toppingRelations' => fn ($q) => $q->lockForUpdate(),
            'items.toppingRelations.topping',
        ]);

        $at = now();
        $sales = app(FlashSaleService::class);
        $availability = app(CartStockService::class);
        $items = $cart->items->map(function (CartItem $ci) use ($at, $sales, $availability) {
            $menuItem = $ci->menuItem;
            $toppingRelations = $ci->toppingRelations;
            $toppingPrice = 0;
            $toppings = [];

            foreach ($toppingRelations as $tr) {
                if (!$tr->topping) continue;
                $toppingPrice += (float) $tr->topping->price;
                $toppings[] = [
                    'id'              => (int) $tr->topping->id,
                    'name'            => $tr->topping->name,
                    'price'           => (float) $tr->topping->price,
                    'price_formatted' => $this->formatPrice((float) $tr->topping->price),
                ];
            }

            $available = $menuItem->is_active && $menuItem->category?->is_active
                && $availability->status($menuItem)['is_available'];
            $sale = $available ? $sales->activeFor($menuItem, $at) : null;
            $unitPrice = $sale['price'] ?? (int) round((float) $menuItem->price);
            $perItemPrice = $unitPrice + $toppingPrice;
            $subtotal     = $perItemPrice * (int) $ci->quantity;

            return [
                'id'           => (int) $ci->id,
                'menu_item_id' => (int) $ci->menu_item_id,
                'menu_item'    => $this->formatMenuItem($menuItem, $unitPrice, $sale, $available),
                'quantity'     => (int) $ci->quantity,
                'spicy_level'  => (int) $ci->spicy_level,
                'note'         => $ci->note,
                'toppings'     => $toppings,
                'topping_ids'  => $toppingRelations->pluck('topping_menu_item_id')->map(fn ($x) => (int) $x)->values()->all(),
                'unit_price'   => $unitPrice,
                'topping_price'=> $toppingPrice,
                'subtotal'     => $subtotal,
                'subtotal_formatted' => $this->formatPrice($subtotal),
            ];
        })->values()->all();

        $totalQuantity = array_sum(array_column($items, 'quantity'));
        $subtotal      = array_sum(array_column($items, 'subtotal'));

        // Tiết kiệm combo (Phase 3) — quản lý cấu hình gợi ý món + đồ uống.
        $combo = app(MenuSuggestionService::class)->comboDiscountForCart($this->cartQuantities($cart), $at);

        return [
            'id'                => (int) $cart->id,
            'user_id'           => (int) $cart->user_id,
            'version'           => (int) $cart->version,
            'items'             => $items,
            'total_items'       => count($items),
            'total_quantity'    => $totalQuantity,
            'subtotal'          => $subtotal,
            'subtotal_formatted'=> $this->formatPrice($subtotal),
            'combo_discount'   => $combo['discount_vnd'],
            'combo_discount_formatted' => $this->formatPrice($combo['discount_vnd']),
            'combo_lines'       => $combo['lines'],
        ];
    }

    /**
     * Thêm một dòng món và kiểm tồn theo tổng số lượng trong giỏ.
     */
    public function addItem(User $user, array $data): CartItem
    {
        $menuItem = MenuItem::findOrFail($data['menu_item_id']);
        if (!$menuItem->is_active || !$menuItem->is_available || !$menuItem->category?->is_active) {
            throw ValidationException::withMessages([
                'menu_item_id' => 'Món này đã hết.',
            ]);
        }

        return DB::transaction(function () use ($user, $data, $menuItem) {
            $cart = $this->lockCart($user);
            $stock = app(CartStockService::class);
            $previous = $stock->cartDemand($this->stockItems($cart));

            // Xác định topping ids + kiểm tra tồn tại
            $toppingIds = $data['topping_ids'] ?? [];
            $validToppings = [];
            if (!empty($toppingIds)) {
                $validToppings = MenuItem::whereIn('id', $toppingIds)
                    ->where('is_active', true)->where('is_available', true)
                    ->whereHas('category', fn ($q) => $q->where('slug', 'topping-them')->where('is_active', true))
                    ->get();
                if ($validToppings->count() !== count($toppingIds)) {
                    throw ValidationException::withMessages([
                        'topping_ids' => 'Một số topping không hợp lệ.',
                    ]);
                }
            }

            // Tạo cart item
            $cartItem = CartItem::create([
                'cart_id'      => $cart->id,
                'menu_item_id' => $menuItem->id,
                'quantity'     => max(1, (int) $data['quantity']),
                'spicy_level'  => max(0, min(7, (int) $data['spicy_level'])),
                'note'         => isset($data['note']) ? mb_substr((string) $data['note'], 0, 200) : null,
            ]);

            // Tạo topping relations
            foreach ($validToppings as $topping) {
                CartItemTopping::create([
                    'cart_item_id'         => $cartItem->id,
                    'topping_menu_item_id' => $topping->id,
                    'quantity'             => 1,
                ]);
            }

            $stock->assertAvailable($stock->cartDemand($this->stockItems($cart)), $previous);
            $cart->increment('version');
            return $cartItem;
        });
    }

    /**
     * Cập nhật 1 cart item.
     */
    public function updateItem(User $user, int $cartItemId, array $data): CartItem
    {
        return DB::transaction(function () use ($user, $cartItemId, $data) {
            $cart = $this->lockCart($user);
            $cartItem = CartItem::where('id', $cartItemId)
                ->where('cart_id', $cart->id)
                ->lockForUpdate()->first();

            if (!$cartItem) {
                throw ValidationException::withMessages([
                    'cart_item_id' => 'Món không tồn tại trong giỏ hàng.',
                ]);
            }
            $this->assertNotComboItem($cart, $cartItem);
            $checkStock = isset($data['quantity']) || isset($data['spicy_level']) || isset($data['topping_ids']);
            $stock = app(CartStockService::class);
            $previous = $checkStock ? $stock->cartDemand($this->stockItems($cart)) : [];
            if (isset($data['quantity'])) {
                $cartItem->quantity = max(1, min(99, (int) $data['quantity']));
            }
            if (isset($data['spicy_level'])) {
                $cartItem->spicy_level = max(0, min(7, (int) $data['spicy_level']));
            }
            if (array_key_exists('note', $data)) {
                $cartItem->note = $data['note'] === null || $data['note'] === ''
                    ? null
                    : mb_substr((string) $data['note'], 0, 200);
            }
            $cartItem->save();

            // Update toppings nếu có
            if (isset($data['topping_ids']) && is_array($data['topping_ids'])) {
                $validToppings = MenuItem::whereIn('id', $data['topping_ids'])
                    ->where('is_active', true)->where('is_available', true)
                    ->whereHas('category', fn ($q) => $q->where('slug', 'topping-them')->where('is_active', true))
                    ->get();
                if ($validToppings->count() !== count($data['topping_ids'])) {
                    throw ValidationException::withMessages([
                        'topping_ids' => 'Một số topping không hợp lệ.',
                    ]);
                }
                // Xóa cũ → tạo mới
                CartItemTopping::where('cart_item_id', $cartItem->id)->delete();
                foreach ($validToppings as $topping) {
                    CartItemTopping::create([
                        'cart_item_id'         => $cartItem->id,
                        'topping_menu_item_id' => $topping->id,
                        'quantity'             => 1,
                    ]);
                }
            }

            if ($checkStock) {
                $stock->assertAvailable($stock->cartDemand($this->stockItems($cart)), $previous);
            }
            $cart->increment('version');
            return $cartItem;
        });
    }

    /**
     * Xóa 1 cart item.
     */
    public function removeItem(User $user, int $cartItemId): void
    {
        DB::transaction(function () use ($user, $cartItemId) {
            $cart = $this->lockCart($user);
            $item = $cart->items()->whereKey($cartItemId)->first();
            if ($item) $this->assertNotComboItem($cart, $item);
            $deleted = CartItem::where('id', $cartItemId)
                ->where('cart_id', $cart->id)
                ->delete();

            if (!$deleted) {
                throw ValidationException::withMessages([
                    'cart_item_id' => 'Món không tồn tại trong giỏ hàng.',
                ]);
            }
            $cart->increment('version');
        });
    }

    private function assertNotComboItem(Cart $cart, CartItem $item): void
    {
        $quantities = [];
        foreach ($cart->items as $cartItem) {
            $id = (int) $cartItem->menu_item_id;
            $quantities[$id] = ($quantities[$id] ?? 0) + (int) $cartItem->quantity;
        }
        foreach (app(MenuSuggestionService::class)->comboDiscountForCart($quantities)['lines'] as $line) {
            if (in_array((int) $item->menu_item_id, [$line['menu_item_id'], $line['suggested_item_id']], true)) {
                throw ValidationException::withMessages(['cart_item_id' => 'Món thuộc combo cần được thay đổi cùng cả combo.']);
            }
        }
    }

    public function removeCombo(User $user, array $itemIds): void
    {
        DB::transaction(function () use ($user, $itemIds) {
            $cart = $this->lockCart($user);
            $items = $cart->items()->lockForUpdate()->get();
            $selected = $this->selectedCartItems($items, $itemIds);
            $quantities = [];
            foreach ($selected as $item) $quantities[$item->menu_item_id] = ($quantities[$item->menu_item_id] ?? 0) + $item->quantity;
            if (!app(MenuSuggestionService::class)->comboDiscountForCart($quantities)['lines']) {
                throw ValidationException::withMessages(['item_ids' => 'Combo không còn trong giỏ hàng.']);
            }
            $cart->items()->whereIn('id', $selected->pluck('id'))->delete();
            $cart->increment('version');
        });
    }

    /**
     * Xóa toàn bộ cart.
     */
    public function clearCart(User $user): void
    {
        DB::transaction(function () use ($user) {
            $cart = $this->lockCart($user);
            CartItem::where('cart_id', $cart->id)->delete();
            $cart->increment('version');
        });
    }

    /**
     * Lấy danh sách topping (menu_items có category = topping-them).
     */
    public function getAvailableToppings(): array
    {
        $availability = app(CartStockService::class);
        return MenuItem::query()
            ->whereHas('category', function ($q) {
                $q->where('slug', 'topping-them')
                  ->where('is_active', true);
            })
            ->where('is_active', true)
            ->where('is_available', true)
            ->orderBy('name')
            ->get(['id', 'slug', 'name', 'price', 'is_available'])
            ->filter(fn (MenuItem $m) => $availability->status($m)['is_available'])
            ->map(fn (MenuItem $m) => [
                'id'              => (int) $m->id,
                'name'            => $m->name,
                'price'           => (float) $m->price,
                'price_formatted' => $this->formatPrice((float) $m->price),
            ])
            ->values()
            ->all();
    }

    /**
     * Checkout: chuyển cart thành order.
     * Trả về Order vừa tạo.
     */
    public function checkout(User $user, string $orderType, string $paymentMethod, ?string $note, string $key, int $version, array $delivery = [], ?array $selectedItemIds = null): Order
    {
        $hash = hash('sha256', json_encode([$orderType, $paymentMethod, $note, $version, $delivery, $selectedItemIds], JSON_THROW_ON_ERROR));
        return DB::transaction(function () use ($user, $orderType, $paymentMethod, $note, $key, $version, $hash, $delivery, $selectedItemIds) {
            $cart = $this->lockCart($user);
            $previous = DB::table('checkout_requests')->where('user_id', $user->id)
                ->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($previous) {
                abort_unless(hash_equals($previous->request_hash, $hash), 409,
                    'Mã yêu cầu đã được sử dụng với nội dung khác.');
                return Order::where('customer_id', $user->id)->findOrFail($previous->order_id);
            }
            if ($orderType !== 'ONLINE') {
                throw ValidationException::withMessages(['order_type' => 'Đặt món trực tuyến hiện chỉ hỗ trợ giao tận nơi.']);
            }
            abort_if($paymentMethod === 'COD' && User::whereKey($user->id)->value('cod_blocked'), 422,
                'Tài khoản của bạn không thể thanh toán khi nhận hàng. Vui lòng chọn thanh toán trước.');
            abort_if(User::whereKey($user->id)->value('cod_penalty_pending')
                && Order::where('customer_id', $user->id)->where('cod_penalty_fee', '>', 0)
                    ->where('status', '!=', 'CANCELLED')->exists(), 409,
                'Bạn có đơn đang chờ thanh toán kèm phụ phí 20.000đ do lần từ chối nhận COD trước. Vui lòng hoàn tất hoặc hủy đơn đó trước khi đặt đơn mới.');
            abort_unless((int) $cart->version === $version, 409,
                'Giỏ hàng đã thay đổi. Vui lòng kiểm tra lại trước khi đặt.');
            $cart->load([
                'items' => fn ($q) => $q->lockForUpdate(),
                'items.menuItem' => fn ($q) => $q->lockForUpdate(),
                'items.toppingRelations' => fn ($q) => $q->lockForUpdate(),
                'items.toppingRelations.topping' => fn ($q) => $q->lockForUpdate(),
            ]);
            $cart->setRelation('items', $this->selectedCartItems($cart->items, $selectedItemIds));

            if ($cart->items->isEmpty()) {
                throw ValidationException::withMessages([
                    'cart' => 'Giỏ hàng trống. Vui lòng thêm món trước khi đặt.',
                ]);
            }

            // Validate BR03: tất cả món phải còn available
            foreach ($cart->items as $ci) {
                abort_unless($ci->quantity >= 1 && $ci->quantity <= 99, 422, 'Số lượng món không hợp lệ.');
                foreach ($ci->toppingRelations as $tr) {
                    abort_unless($tr->topping && $tr->topping->is_active && $tr->topping->is_available
                        && $tr->topping->category?->slug === 'topping-them' && $tr->topping->category?->is_active,
                        422, 'Topping không còn khả dụng. Vui lòng sửa giỏ hàng.');
                }
                if (!$ci->menuItem || !$ci->menuItem->is_active || !$ci->menuItem->is_available || !$ci->menuItem->category?->is_active) {
                    throw ValidationException::withMessages([
                        'cart' => sprintf('Món "%s" hiện không khả dụng. Vui lòng xóa khỏi giỏ.', $ci->menuItem->name ?? '(không rõ)'),
                    ]);
                }
            }

            $stock = app(CartStockService::class);
            $stock->assertAvailable($stock->cartDemand($cart->items), lock: true);

            $order = Order::create([
                'code'           => $this->generateOrderCode(),
                'customer_id'    => $user->id,
                'recipient_name'  => $delivery['recipient_name'] ?? null,
                'recipient_phone' => $delivery['recipient_phone'] ?? null,
                'delivery_address'=> $delivery['delivery_address'] ?? null,
                'order_type'     => 'ONLINE',
                'payment_method' => $paymentMethod,
                'note'           => $note,
                'status'         => 'PENDING',
                'placed_at'      => now(),
                'subtotal'       => 0,
                'discount_amount'=> 0,
                'total_amount'   => 0,
            ]);

            $subtotal = 0;
            $pricingAt = now();

            foreach ($cart->items as $ci) {
                $menuItem = $ci->menuItem;
                $unitPrice    = Money::minor(app(FlashSaleService::class)->priceFor($menuItem, $pricingAt));
                $toppingPrice = 0;
                $toppingData  = [];

                foreach ($ci->toppingRelations as $tr) {
                    if (!$tr->topping) continue;
                    $tp = Money::minor($tr->topping->price);
                    $toppingPrice += $tp;
                    $toppingData[] = [
                        'topping_menu_item_id' => (int) $tr->topping->id,
                        'quantity'             => 1,
                        'unit_price'           => Money::decimal($tp),
                        'subtotal'             => Money::decimal($tp * (int) $ci->quantity),
                        'created_at'           => now(),
                        'updated_at'           => now(),
                    ];
                }

                $perItemPrice = $unitPrice + $toppingPrice;
                $itemSubtotal = $perItemPrice * (int) $ci->quantity;
                $subtotal += $itemSubtotal;

                $orderItem = OrderItem::create([
                    'order_id'              => $order->id,
                    'menu_item_id'          => $menuItem->id,
                    'item_name'             => $menuItem->name,
                    'unit_price'            => Money::decimal($unitPrice),
                    'quantity'              => (int) $ci->quantity,
                    'subtotal'              => Money::decimal($itemSubtotal),
                    'note'                  => $ci->note,
                    'spicy_level_override'  => (int) $ci->spicy_level,
                    'status'                => 'PENDING',
                ]);

                if (!empty($toppingData)) {
                    foreach ($toppingData as &$td) {
                        $td['order_item_id'] = $orderItem->id;
                    }
                    unset($td);
                    OrderItemTopping::insert($toppingData);
                }
            }

            $order->subtotal     = Money::decimal($subtotal);
            $customer = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $codPenaltyFee = $customer->cod_penalty_pending
                ? (int) config('checkout.cod_refusal_penalty') : 0;
            $points = (int) ($delivery['points_redeemed'] ?? 0);

            // Preview voucher trước (chỉ validate + tính số tiền giảm, không ghi DB).
            // Apply thật sau khi đã có order.id để có thể ghi voucher_usages.
            $voucherCode = isset($delivery['voucher_code']) ? trim((string) $delivery['voucher_code']) : null;
            $voucherDiscountVnd = 0; // đơn vị VND (đồng bộ với Voucher::calculateDiscount)
            if ($voucherCode !== null && $voucherCode !== '') {
                // subtotal ở đây là minor units (cents) → chuyển sang VND để truyền vào VoucherService.
                $voucherPreview = app(VoucherService::class)
                    ->preview($customer, $voucherCode, (float) Money::decimal($subtotal));
                $voucherDiscountVnd = (int) ($voucherPreview['discount'] ?? 0);
            }

            // Preview promotion tự động (Phase 2). CartContext nhận items + subtotal(VND)
            // từ cart đã lock. Apply thật sau khi có order.id.
            $promotionContext = $this->buildCartContext($cart, $subtotal, $pricingAt);
            $promotionDiscountVnd = app(PromotionService::class)->preview($promotionContext)->totalDiscountVnd;

            // Tiết kiệm combo (Phase 3): món chính + món gợi ý do quản lý cấu hình.
            $comboResult = app(MenuSuggestionService::class)
                ->comboDiscountForCart($this->cartQuantities($cart), $pricingAt);
            $comboDiscountVnd = $comboResult['discount_vnd'];

            $pricing = app(DeliveryPricingService::class)->quote(
                isset($delivery['delivery_latitude']) ? (float) $delivery['delivery_latitude'] : null,
                isset($delivery['delivery_longitude']) ? (float) $delivery['delivery_longitude'] : null,
                $subtotal, $points, (int) $customer->loyalty_points,
                $voucherDiscountVnd, $promotionDiscountVnd, $comboDiscountVnd, $codPenaltyFee);
            abort_if(isset($delivery['quoted_total']) && Money::minor($delivery['quoted_total']) !== Money::minor($pricing['total']),
                409, 'Giá hoặc ưu đãi đã thay đổi. Vui lòng kiểm tra tổng tiền và xác nhận lại.');
            $order->fill([
                'shipping_fee' => $pricing['shipping_fee'], 'discount_amount' => $pricing['discount'],
                'cod_penalty_fee' => $codPenaltyFee,
                'total_amount' => $pricing['total'], 'points_redeemed' => $points,
                'delivery_latitude' => $delivery['delivery_latitude'],
                'delivery_longitude' => $delivery['delivery_longitude'],
                'delivery_distance_km' => $pricing['distance_km'],
            ]);
            $order->save();

            foreach ($comboResult['lines'] as $line) {
                DB::table('order_combo_discounts')->insert([
                    'order_id' => $order->id,
                    'suggestion_id' => $line['suggestion_id'],
                    'main_item_id' => $line['menu_item_id'],
                    'suggested_item_id' => $line['suggested_item_id'],
                    'main_item_name' => $line['main_item_name'],
                    'suggested_item_name' => $line['suggested_item_name'],
                    'quantity' => $line['quantity'],
                    'original_unit_price' => $line['original_unit_price'],
                    'combo_unit_price' => $line['combo_price'],
                    'discount_amount' => $line['saving'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // Sau khi đã có order.id → apply voucher (ghi voucher_usages + tăng used_count).
            if ($voucherCode !== null && $voucherCode !== '') {
                app(VoucherService::class)->apply($customer, $order, $voucherCode);
            }

            // Apply promotion tự động (ghi promotion_usages + tăng used_count).
            if ($promotionDiscountVnd > 0) {
                app(PromotionService::class)->apply($promotionContext, $order->id);
            }

            app(DeliveryPricingService::class)->redeem($order, $customer, $points);
            app(OnlineOrderService::class)->createInvoice($order);
            app(OnlineOrderService::class)->event($order, $user, 'PLACED');

            // Xóa cart sau khi checkout
            CartItem::where('cart_id', $cart->id)->whereIn('id', $cart->items->pluck('id'))->delete();
            $cart->increment('version');
            DB::table('checkout_requests')->insert([
                'user_id' => $user->id, 'idempotency_key' => $key,
                'request_hash' => $hash, 'order_id' => $order->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            app(StaffNotificationService::class)->orderCreated($order);
            return $order;
        }, 3);
    }

    private function stockItems(Cart $cart): \Illuminate\Support\Collection
    {
        return $cart->items()->lockForUpdate()->with([
            'menuItem',
            'toppingRelations' => fn ($query) => $query->lockForUpdate(),
        ])->get();
    }

    public function selectedCartItems(\Illuminate\Support\Collection $items, ?array $selectedItemIds): \Illuminate\Support\Collection
    {
        if ($selectedItemIds === null) return $items;
        $ids = array_values(array_unique(array_map('intval', $selectedItemIds)));
        $selected = $items->filter(fn (CartItem $item) => in_array((int) $item->id, $ids, true))->values();
        if (!$ids || $selected->count() !== count($ids)) {
            throw ValidationException::withMessages(['selected_item_ids' => 'Hãy chọn ít nhất một món hợp lệ trong giỏ.']);
        }

        $quantities = [];
        foreach ($items as $item) $quantities[(int) $item->menu_item_id] = ($quantities[(int) $item->menu_item_id] ?? 0) + (int) $item->quantity;
        $comboLines = app(MenuSuggestionService::class)->comboDiscountForCart($quantities)['lines'];
        foreach ($comboLines as $line) {
            $mainSelected = $selected->contains(fn (CartItem $item) => (int) $item->menu_item_id === $line['menu_item_id']);
            $sideSelected = $selected->contains(fn (CartItem $item) => (int) $item->menu_item_id === $line['suggested_item_id']);
            if ($mainSelected !== $sideSelected) {
                throw ValidationException::withMessages(['selected_item_ids' => 'Combo phải được chọn cùng cả món và nước.']);
            }
        }
        return $selected;
    }

    /**
     * Số lượng từng món trong giỏ: [menu_item_id => quantity].
     * Dùng để tính tiết kiệm combo (Phase 3).
     *
     * @return array<int, int>
     */
    private function cartQuantities(Cart $cart): array
    {
        $quantities = [];
        foreach ($cart->items as $ci) {
            $quantities[(int) $ci->menu_item_id] = ($quantities[(int) $ci->menu_item_id] ?? 0) + (int) $ci->quantity;
        }

        return $quantities;
    }

    /**
     * Generate order code ngắn gọn: ORD-yyyymmdd-NNNN.
     */
    private function generateOrderCode(): string
    {
        return app(OrderCodeGenerator::class)->next();
    }

    /**
     * Xây CartContext (Phase 2) từ Cart model + subtotal (minor units).
     * subtotal truyền vào đã là minor units → convert sang VND major units cho rule engine.
     */
    private function buildCartContext(Cart $cart, int $subtotalMinor, \Carbon\CarbonInterface $at): CartContext
    {
        $lines = [];
        foreach ($cart->items as $ci) {
            $menuItem = $ci->menuItem;
            if (!$menuItem) continue;
            $unitPrice = Money::minor(app(FlashSaleService::class)->priceFor($menuItem, $at)); // VND major units.
            foreach ($ci->toppingRelations as $tr) {
                if ($tr->topping) $unitPrice += Money::minor($tr->topping->price);
            }
            $lines[] = new CartLine(
                menuItemId: (int) $menuItem->id,
                categoryId: (int) ($menuItem->category_id ?? 0),
                quantity: (int) $ci->quantity,
                unitPriceVnd: $unitPrice,
            );
        }
        return new CartContext(
            items: $lines,
            subtotal: (int) Money::decimal($subtotalMinor), // convert minor → VND major.
            channel: Channel::ONLINE,
            now: $at,
            userId: (int) $cart->user_id,
        );
    }

    private function formatPrice(float $amount): string
    {
        return number_format($amount, 0, ',', '.') . ' đ';
    }

    private function formatMenuItem(MenuItem $m, int $price, ?array $sale, bool $available): array
    {
        return [
            'id'                  => (int) $m->id,
            'name'                => $m->name,
            'slug'                => $m->slug,
            'image_url'           => $m->image_url,
            'price'               => $price,
            'price_formatted'     => $this->formatPrice($price),
            'flash_sale'          => $sale,
            'is_available'        => $available,
            'spicy_level'         => (int) $m->spicy_level,
            'size'                => $m->size,
            'preparation_minutes' => (int) $m->preparation_minutes,
            'category_name'       => $m->category?->name,
            'category_slug'       => $m->category?->slug,
        ];
    }
}
