<?php

namespace App\Services;

use App\Models\{Ingredient, InventoryLot, InventoryTransaction};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InventoryLotService
{
    /** Callers changing stock hold the ingredient row lock before taking any lot locks. */
    public function available(array $ingredientIds, bool $lock = false, ?string $date = null): array
    {
        if ($ingredientIds === []) return [];

        $query = InventoryLot::whereIn('ingredient_id', $ingredientIds)->usable($date ?? InventoryLot::today());
        if ($lock) {
            return $query->orderBy('ingredient_id')->orderBy('id')->lockForUpdate()->get()
                ->groupBy('ingredient_id')->map(fn ($lots) => (int) $lots->sum('quantity_remaining'))->all();
        }

        return $query->groupBy('ingredient_id')->selectRaw('ingredient_id, SUM(quantity_remaining) AS quantity')
            ->pluck('quantity', 'ingredient_id')->map(fn ($quantity) => (int) $quantity)->all();
    }

    public function create(Ingredient $ingredient, int $quantity, string $expiry, array $source = []): InventoryLot
    {
        $receivedAt = $source['received_at'] ?? now();

        return InventoryLot::create($source + [
            'code' => 'LO-'.strtoupper((string) Str::ulid()),
            'ingredient_id' => $ingredient->id,
            'quantity_remaining' => $quantity,
            'expiry_date' => $expiry,
            'received_at' => $receivedAt,
        ]);
    }

    public function unassigned(Ingredient $ingredient): int
    {
        $assigned = InventoryLot::where('ingredient_id', $ingredient->id)->lockForUpdate()->get(['quantity_remaining']);

        return max(0, (int) $ingredient->quantity_in_stock - (int) $assigned->sum('quantity_remaining'));
    }

    public function take(Ingredient $ingredient, int $quantity, array $payload): array
    {
        $query = InventoryLot::where('ingredient_id', $ingredient->id);
        if (isset($payload['lot_id'])) {
            $query->whereKey($payload['lot_id']);
        } elseif ($payload['type'] === 'WASTE') {
            throw ValidationException::withMessages(['lot_id' => 'Chọn lô cần hủy trong mục Lô hàng.']);
        }

        $mayTakeQuarantined = $payload['type'] === 'WASTE' || ($payload['reason_code'] ?? null) === 'SUPPLIER_RETURN';
        $date = $payload['lot_date'] ?? InventoryLot::today();
        if (!$mayTakeQuarantined) $query->usable($date);
        $lots = $query->orderBy('expiry_date')->orderBy('received_at')->orderBy('id')->lockForUpdate()->get();

        if ((int) $lots->sum('quantity_remaining') < $quantity) {
            throw ValidationException::withMessages(['quantity' => 'Số lượng vượt tồn còn lại của lô hoặc tồn có thể sử dụng.']);
        }

        $remaining = $quantity;
        $movements = [];
        foreach ($lots as $lot) {
            $taken = min($remaining, $lot->quantity_remaining);
            if ($taken === 0) continue;
            $lot->decrement('quantity_remaining', $taken);
            $movements[$lot->id] = ['quantity' => -$taken];
            $remaining -= $taken;
            if ($remaining === 0) break;
        }

        return $movements;
    }

    public function record(InventoryTransaction $transaction, array $movements): void
    {
        $transaction->lots()->attach($movements);
    }
}
