<?php

namespace App\Services;

use App\Models\CartItem;
use App\Models\OrderItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CartStockService
{
    private ?array $menuStock = null;

    /** Whether a customer can order at least one portion without toppings. */
    public function status(object $menu): array
    {
        if (!$menu->is_available) return ['is_available' => false, 'reason' => 'manual'];

        $line = (new OrderItem([
            'menu_item_id' => $menu->id,
            'quantity' => 1,
            'spicy_level_override' => 0,
        ]))->setRelation('menuItem', $menu)->setRelation('toppings', collect());
        $required = array_filter($this->ingredientDemand(collect([$line])));
        if ($required !== []) {
            $this->menuStock ??= $this->remaining(DB::table('ingredients')->pluck('id')->all(), false);
            foreach ($required as $id => $quantity) {
                if (($this->menuStock[$id] ?? 0) < $quantity) {
                    return ['is_available' => false, 'reason' => 'ingredient'];
                }
            }
        }

        return ['is_available' => true, 'reason' => null];
    }

    /** @param Collection<int, CartItem> $items */
    public function cartDemand(Collection $items): array
    {
        $lines = $items->map(fn (CartItem $item) => (new OrderItem([
            'menu_item_id' => $item->menu_item_id,
            'quantity' => $item->quantity,
            'spicy_level_override' => $item->spicy_level,
        ]))->setRelation('menuItem', $item->menuItem)
            ->setRelation('toppings', $item->toppingRelations));

        return $this->ingredientDemand($lines);
    }

    /**
     * Check only increases during cart edits so a customer can reduce an existing shortage.
     * Checkout locks ingredient rows before reading demand reserved by other orders.
     *
     * @param array<int, int> $required
     * @param array<int, int> $previous
     */
    public function assertAvailable(array $required, array $previous = [], bool $lock = false): void
    {
        $increased = array_filter($required, fn ($quantity, $id) => $quantity > ($previous[$id] ?? 0), ARRAY_FILTER_USE_BOTH);
        if ($increased === []) return;

        $remaining = $this->remaining(array_keys($increased), $lock);
        foreach ($increased as $id => $quantity) {
            if ($remaining[$id] < $quantity) {
                throw ValidationException::withMessages([
                    'cart' => 'Số lượng quý khách chọn vượt quá số lượng còn lại của nhà hàng. Xin quý khách thông cảm và chúng tôi xin lỗi vì sự bất tiện này. Vui lòng giảm số lượng hoặc chọn món khác.',
                ]);
            }
        }
    }

    private function remaining(array $ingredientIds, bool $lock): array
    {
        if ($lock) {
            DB::table('ingredients')->whereIn('id', $ingredientIds)->orderBy('id')->lockForUpdate()->get(['id']);
        }
        $available = app(InventoryLotService::class)->available($ingredientIds, $lock);
        $pending = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('order_items.status', 'PENDING')->whereNull('order_items.inventory_deducted_at')
            ->whereNotIn('orders.status', ['CANCELLED', 'COMPLETED'])
            ->with(['menuItem', 'toppings' => fn ($query) => $query->when($lock, fn ($query) => $query->lockForUpdate())])
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get(['order_items.*']);
        $reserved = $this->ingredientDemand($pending);
        $lastClose = DB::table('daily_stock_sheets')->where('status', 'CLOSED')->max('closed_at');
        $used = app(ExpectedUsageService::class)->undeductedBetween($lastClose, now(), $lock)['by_ingredient'];

        $remaining = [];
        foreach ($ingredientIds as $id) {
            $remaining[$id] = max(0, ($available[$id] ?? 0) - ($reserved[$id] ?? 0) - ($used[$id]['quantity'] ?? 0));
        }
        return $remaining;
    }

    /** @param Collection<int, OrderItem> $items */
    private function ingredientDemand(Collection $items): array
    {
        if ($items->isEmpty()) return [];

        $menuIds = $items->pluck('menu_item_id')->merge($items->flatMap(fn (OrderItem $item) =>
            $item->toppings->pluck('topping_menu_item_id')))->unique();
        $recipes = DB::table('menu_item_ingredient as recipe')->join('ingredients as ingredient', 'ingredient.id', '=', 'recipe.ingredient_id')
            ->whereIn('recipe.menu_item_id', $menuIds)
            ->where(fn ($query) => $query->whereNull('recipe.unit_override')->orWhereColumn('recipe.unit_override', 'ingredient.unit'))
            ->get(['recipe.menu_item_id', 'recipe.ingredient_id', 'recipe.quantity_required', 'recipe.waste_factor', 'ingredient.code'])
            ->groupBy('menu_item_id');

        $demand = [];
        foreach ($items as $item) {
            $parts = [[$item->menu_item_id, (int) $item->quantity]];
            foreach ($item->toppings as $topping) {
                $parts[] = [$topping->topping_menu_item_id, (int) $item->quantity * (int) $topping->quantity];
            }
            foreach ($parts as [$menuId, $quantity]) {
                foreach ($recipes->get($menuId, []) as $recipe) {
                    $id = (int) $recipe->ingredient_id;
                    $need = (int) ceil((int) $recipe->quantity_required * (float) $recipe->waste_factor * $quantity
                        * $item->recipeSpicyMultiplier((int) $menuId, $recipe->code));
                    $demand[$id] = ($demand[$id] ?? 0) + $need;
                }
            }
        }

        return $demand;
    }
}
