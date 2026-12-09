<?php

namespace App\Http\Controllers\Api;

use App\Enums\Channel;
use App\Http\Controllers\Controller;
use App\Services\{CartContext, CartLine, CartStockService, DeliveryPricingService, FlashSaleService, MenuSuggestionService, Money, PromotionService};
use App\Services\Payment\PayPalService;
use Illuminate\Http\Request;

class CheckoutQuoteController extends Controller
{
    public function config()
    {
        return response()->json(config('checkout'));
    }

    public function quote(Request $request, DeliveryPricingService $pricing)
    {
        $data = $request->validate([
            'order_type' => ['required', 'in:ONLINE'],
            'payment_method' => ['sometimes', 'in:COD,PREPAID'],
            'delivery_latitude' => ['required', 'numeric', 'between:-90,90'],
            'delivery_longitude' => ['required', 'numeric', 'between:-180,180'],
            'points_redeemed' => ['sometimes', 'integer', 'min:0'],
            'voucher_code' => ['nullable', 'string', 'max:50'],
            'selected_item_ids' => ['sometimes', 'array', 'min:1'],
            'selected_item_ids.*' => ['required', 'integer', 'distinct'],
        ], ['order_type.in' => 'Đặt món trực tuyến hiện chỉ hỗ trợ giao tận nơi.']);
        abort_if(($data['payment_method'] ?? 'COD') === 'COD'
            && \App\Models\User::whereKey($request->user()->id)->value('cod_blocked'), 422,
            'Tài khoản của bạn không thể thanh toán khi nhận hàng. Vui lòng chọn thanh toán trước.');
        $cart = \App\Models\Cart::where('user_id', $request->user()->id)
            ->with(['items.menuItem.category', 'items.toppingRelations.topping.category'])->first();
        if ($cart) $cart->setRelation('items', app(\App\Services\CartService::class)->selectedCartItems($cart->items, $data['selected_item_ids'] ?? null));
        $stock = app(CartStockService::class);
        $stock->assertAvailable($stock->cartDemand($cart?->items ?? collect()));
        $subtotal = 0;
        $lines = [];
        $at = now();
        $sales = app(FlashSaleService::class);
        foreach ($cart?->items ?? [] as $item) {
            $menu = $item->menuItem;
            abort_unless($menu?->is_active && $menu->is_available && $menu->category?->is_active,
                422, 'Món hoặc topping đã hết. Vui lòng kiểm tra lại giỏ hàng.');
            $unit = Money::minor($sales->priceFor($menu, $at));
            foreach ($item->toppingRelations as $relation) {
                $topping = $relation->topping;
                abort_unless($topping?->is_active && $topping->is_available
                    && $topping->category?->slug === 'topping-them' && $topping->category?->is_active,
                    422, 'Topping không còn khả dụng. Vui lòng sửa giỏ hàng.');
                $unit += Money::minor($topping->price);
            }
            $subtotal += $unit * $item->quantity;
            $lines[] = new CartLine(
                menuItemId: (int) $item->menuItem->id,
                categoryId: (int) ($item->menuItem->category_id ?? 0),
                quantity: (int) $item->quantity,
                unitPriceVnd: $unit,
            );
        }

        // Preview voucher (chỉ validate + tính tiền, không ghi DB).
        $voucherDiscountVnd = 0;
        $voucherPreview = null;
        $voucherError = null;
        if (!empty($data['voucher_code'])) {
            try {
                $voucherPreview = app(\App\Services\VoucherService::class)
                    ->preview($request->user(), $data['voucher_code'], (float) Money::decimal($subtotal));
                $voucherDiscountVnd = (int) ($voucherPreview['discount'] ?? 0);
            } catch (\Illuminate\Validation\ValidationException $e) {
                $voucherError = $e->errors()['voucher_code'][0] ?? 'Mã giảm giá không hợp lệ.';
            }
        }

        // Preview promotion tự động (Phase 2).
        $promotionResult = null;
        if (!empty($lines)) {
            $context = new CartContext(
                items: $lines,
                subtotal: (int) Money::decimal($subtotal),
                channel: Channel::ONLINE,
                now: $at,
                userId: (int) $request->user()->id,
            );
            $promotionResult = app(PromotionService::class)->preview($context)->toArray();
        }
        $promotionDiscountVnd = (int) ($promotionResult['total_discount'] ?? 0);

        // Tiết kiệm combo (Phase 3) — gợi ý món + đồ uống do quản lý cấu hình.
        $quantities = [];
        foreach ($cart?->items ?? [] as $item) {
            $id = (int) $item->menu_item_id;
            $quantities[$id] = ($quantities[$id] ?? 0) + (int) $item->quantity;
        }
        $combo = app(MenuSuggestionService::class)->comboDiscountForCart($quantities, $at);

        $payload = $pricing->quote($data['delivery_latitude'], $data['delivery_longitude'], $subtotal, (int) ($data['points_redeemed'] ?? 0),
            (int) $request->user()->loyalty_points, $voucherDiscountVnd, $promotionDiscountVnd,
            $combo['discount_vnd'],
            \App\Models\User::whereKey($request->user()->id)->value('cod_penalty_pending')
                ? (int) config('checkout.cod_refusal_penalty') : 0);
        $payload['voucher'] = $voucherPreview;
        $payload['voucher_error'] = $voucherError;
        $payload['promotions'] = $promotionResult;
        $payload['combo'] = [
            'discount' => $combo['discount_vnd'],
            'lines' => $combo['lines'],
        ];
        $paypal = app(PayPalService::class);
        if ($paypal->configured()) $payload['paypal_sandbox_amount'] = $paypal->sandboxAmount($payload['total']);

        return response()->json($payload);
    }
}
