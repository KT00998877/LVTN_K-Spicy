<?php

namespace App\Services;

use Carbon\CarbonInterface;
use App\Models\MenuItem;
use App\Models\MenuItemSuggestion;

/**
 * MenuSuggestionService — gợi ý combo do quản lý cấu hình (Phase 3).
 *
 * 2 nhóm chức năng:
 *  1. Đọc: gợi ý cho menu (public) — gom 1 query cho cả trang, không N+1.
 *  2. Tính tiền: tiết kiệm combo cho 1 giỏ hàng (dùng khi quote + checkout).
 *
 * Quy tắc tính combo:
 *  - 1 combo = 1 món chính + 1 món gợi ý.
 *  - Số combo khả dụng = min(số lượng món chính, số lượng món gợi ý) còn lại.
 *  - Tiết kiệm = (giá món chính + giá món gợi ý) - combo_price, nhân với số combo.
 *  - Món gợi ý không còn khả dụng (hết hàng) → không áp combo cho món đó.
 *
 * Đơn vị tiền: VND (major units, integer) — đồng bộ CartContext/PromotionRuleEngine.
 */
class MenuSuggestionService
{
    private ?CartStockService $availability = null;

    public function minimumComboPrice(MenuItem $main, MenuItem $side): int
    {
        $totalMinor = Money::minor($main->cost_price ?? 0) + Money::minor($side->cost_price ?? 0);
        return (int) ceil($totalMinor / 100);
    }

    /** Các combo có giảm giá và cả hai món còn bán để quảng bá cho khách. */
    public function featuredCombos(int $limit = 3): array
    {
        $rows = MenuItemSuggestion::query()
            ->with(['menuItem.category', 'suggestedItem.category'])
            ->where('is_active', true)
            ->whereNotNull('combo_price')
            ->orderBy('sort_order')->orderBy('id')->get();

        return $rows->map(fn (MenuItemSuggestion $row) => $this->promotionFor($row))
            ->filter()->take($limit)->values()->all();
    }

    public function promotionFor(MenuItemSuggestion $row, ?CarbonInterface $at = null): ?array
    {
        $row->loadMissing(['menuItem.category', 'suggestedItem.category']);
        if (!$row->is_active || $row->combo_price === null) return null;
        $combo = $this->format($row, $at);
        if (!$combo || $combo['saving'] <= 0) return null;

        return [...$combo, 'main_item' => [
            'id' => (int) $row->menuItem->id,
            'name' => $row->menuItem->name,
            'slug' => $row->menuItem->slug,
            'image_url' => $row->menuItem->image_url,
        ]];
    }

    /**
     * Gợi ý theo món chính: [menu_item_id => list<suggestion>].
     *
     * @param  list<int>  $menuItemIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function forMenuItems(array $menuItemIds): array
    {
        $menuItemIds = array_values(array_unique(array_map('intval', $menuItemIds)));
        if (empty($menuItemIds)) return [];

        $rows = MenuItemSuggestion::query()
            ->with(['menuItem.category', 'suggestedItem.category'])
            ->whereIn('menu_item_id', $menuItemIds)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            $formatted = $this->format($row);
            if ($formatted === null) continue;
            $grouped[(int) $row->menu_item_id][] = $formatted;
        }

        return $grouped;
    }

    /**
     * Gợi ý của 1 món (dùng cho chi tiết món).
     *
     * @return list<array<string, mixed>>
     */
    public function forMenuItem(int $menuItemId): array
    {
        return $this->forMenuItems([$menuItemId])[$menuItemId] ?? [];
    }

    /**
     * Tính tiết kiệm combo cho 1 giỏ hàng.
     *
     * @param  array<int, int>  $quantities  map menu_item_id => số lượng trong giỏ
     * @return array{discount_vnd: int, lines: list<array<string, mixed>>}
     */
    public function comboDiscountForCart(array $quantities, ?CarbonInterface $at = null): array
    {
        $quantities = array_map('intval', $quantities);
        $quantities = array_filter($quantities, fn ($q) => $q > 0);
        if (empty($quantities)) return ['discount_vnd' => 0, 'lines' => []];
        $at ??= now();

        $suggestions = MenuItemSuggestion::query()
            ->with(['menuItem.category', 'suggestedItem.category'])
            ->where('is_active', true)
            ->whereNotNull('combo_price')
            ->whereIn('menu_item_id', array_keys($quantities))
            ->get();

        // Chuẩn bị dữ liệu giá + loại bỏ gợi ý không dùng được.
        $candidates = [];
        foreach ($suggestions as $row) {
            $combo = $this->promotionFor($row, $at);
            if (!$combo) continue;

            $candidates[] = [
                'row' => $row,
                'main_id' => (int) $row->menu_item_id,
                'side_id' => (int) $row->suggested_item_id,
                'saving' => $combo['saving'],
                'combo_price' => $combo['combo_price'],
                'original_unit_price' => $combo['original_price'],
            ];
        }

        // Ưu tiên combo tiết kiệm nhiều nhất để khi thiếu món gợi ý thì
        // phần giảm vẫn đúng với món khách quan tâm nhất.
        usort($candidates, fn ($a, $b) => $b['saving'] <=> $a['saving']);

        $remaining = $quantities;
        $discount = 0;
        $lines = [];

        foreach ($candidates as $candidate) {
            $count = min($remaining[$candidate['main_id']] ?? 0, $remaining[$candidate['side_id']] ?? 0);
            if ($count <= 0) continue;

            $remaining[$candidate['main_id']] -= $count;
            $remaining[$candidate['side_id']] -= $count;

            $saving = $candidate['saving'] * $count;
            $discount += $saving;

            $row = $candidate['row'];
            $lines[] = [
                'suggestion_id'   => (int) $row->id,
                'title'           => $this->titleFor($row),
                'menu_item_id'    => $candidate['main_id'],
                'suggested_item_id' => $candidate['side_id'],
                'main_item_name' => $row->menuItem->name,
                'suggested_item_name' => $row->suggestedItem->name,
                'quantity'        => $count,
                'combo_price'     => $candidate['combo_price'],
                'original_unit_price' => $candidate['original_unit_price'],
                'saving'          => $saving,
            ];
        }

        return ['discount_vnd' => $discount, 'lines' => $lines];
    }

    /**
     * Định dạng 1 gợi ý cho API. Trả null nếu món gợi ý không còn khả dụng.
     *
     * @return array<string, mixed>|null
     */
    private function format(MenuItemSuggestion $row, ?CarbonInterface $at = null): ?array
    {
        $at ??= now();
        if (($row->starts_at && $at->lt($row->starts_at)) || ($row->ends_at && $at->gte($row->ends_at))) {
            return null;
        }

        $main = $row->menuItem;
        $side = $row->suggestedItem;
        if (!$main || !$side) return null;

        $sales = app(FlashSaleService::class);
        $sideAvailable = $this->isOrderable($side);
        $sidePrice = $sales->priceFor($side, $at);
        $original = $sales->priceFor($main, $at) + $sidePrice;
        $comboPrice = $row->combo_price === null ? null : (int) round((float) $row->combo_price);
        if ($comboPrice !== null && $comboPrice < $this->minimumComboPrice($main, $side)) return null;
        $saving = $comboPrice === null ? 0 : max(0, $original - $comboPrice);
        if ($comboPrice !== null && ($saving <= 0 || $sales->activeFor($main, $at) || $sales->activeFor($side, $at)
            || !$this->isOrderable($main) || !$sideAvailable)) return null;

        return [
            'id'          => (int) $row->id,
            'title'       => $this->titleFor($row),
            'message'     => $row->message,
            'combo_price' => $comboPrice,
            'combo_price_formatted' => $comboPrice === null ? null : $this->formatPrice($comboPrice),
            'starts_at' => $row->starts_at?->toIso8601String(),
            'ends_at' => $row->ends_at?->toIso8601String(),
            'original_price' => $original,
            'original_price_formatted' => $this->formatPrice($original),
            'saving'      => $saving,
            'saving_formatted' => $saving > 0 ? $this->formatPrice($saving) : null,
            'suggested_item' => [
                'id'          => (int) $side->id,
                'name'        => $side->name,
                'price'       => $sidePrice,
                'price_formatted' => $this->formatPrice($sidePrice),
                'image_url'   => $side->image_url,
                'is_available' => $sideAvailable,
            ],
        ];
    }

    /** Món còn bán + còn khả dụng (dùng cả auto-availability). */
    private function isOrderable(MenuItem $item): bool
    {
        if (!$item->is_active || !$item->is_available) return false;
        if (!$item->category?->is_active) return false;

        // Dùng chung 1 instance để tận dụng cache tồn kho của availability service.
        $this->availability ??= app(CartStockService::class);

        return $this->availability->status($item)['is_available'];
    }

    /** Tiêu đề hiển thị — quản lý có thể ghi đè, nếu không thì sinh tự động. */
    private function titleFor(MenuItemSuggestion $row): string
    {
        if (!empty($row->title)) return $row->title;

        $main = $row->menuItem?->name ?? 'Món';
        $side = $row->suggestedItem?->name ?? 'món đi kèm';

        return "Combo {$main} + {$side}";
    }

    private function formatPrice(float|int $amount): string
    {
        return number_format((float) $amount, 0, ',', '.') . ' đ';
    }
}
