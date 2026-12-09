<?php

namespace App\Services;

use App\Models\{Ingredient, InventoryLot, InventoryTransaction, PurchaseOrder, StockImport, Stocktake};
use App\Models\StockImportItem;
use App\Models\StocktakeItem;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * InventoryService — cổng duy nhất cho MỌI thay đổi tồn kho.
 *
 *  Tất cả mutation đều phải đi qua:
 *    - increaseStock(): nhập kho (từ stock import hoặc thủ công)
 *    - decreaseStock(): xuất kho (sẽ dùng cho SALE / WASTE trong phase sau)
 *    - adjustStock():   điều chỉnh tới 1 giá trị tuyệt đối (stocktake hoặc thủ công)
 *    - confirmImport(): xác nhận phiếu nhập DRAFT (gọi increaseStock cho từng item)
 *    - completeStocktake(): hoàn tất kiểm kê (gọi adjustStock cho từng item)
 *
 *  Đảm bảo:
 *    - DB::transaction cho mỗi unit-of-work.
 *    - lockForUpdate trên ingredient rows để chống race condition.
 *    - Mỗi mutation tạo đúng 1 row inventory_transactions (audit trail).
 *    - Không bao giờ cho stock âm (BR-INV-04).
 *    - idempotency cho confirm import: gọi 2 lần vẫn chỉ cộng stock 1 lần (BR-INV-03).
 */
class InventoryService
{
    public function __construct(private readonly InventoryLotService $lots) {}

    /* =====================================================================
     * 1. INCREASE STOCK (nhập kho)
     * =====================================================================
     */

    /**
     * Cộng tồn kho cho 1 ingredient, ghi 1 bản ghi IMPORT.
     *
     * @param array{
     *   ingredient_id:int,
     *   quantity:int,
     *   unit_price:float,
     *   note?:string,
     *   reference_type?:string,
     *   reference_id?:int,
     *   request_key?:string|null
     * } $payload
     *
     * @return InventoryTransaction
     */
    public function increaseStock(array $payload, int $performedBy): InventoryTransaction
    {
        return DB::transaction(function () use ($payload, $performedBy) {
            $this->assertStockKeys($payload, ['ingredient_id', 'quantity', 'unit_price']);
            $ingredient = $this->lockIngredient((int) $payload['ingredient_id']);
            $before = (int) $ingredient->quantity_in_stock;
            $qty = $this->integerQuantity($payload['quantity'], 'quantity');
            if ($qty <= 0) {
                throw ValidationException::withMessages(['quantity' => 'Số lượng nhập phải > 0.']);
            }
            $after = $this->guardOverflow($before + $qty);

            // Idempotency: nếu request_key đã được ghi trước đó → trả về bản ghi cũ.
            if (!empty($payload['request_key'])) {
                $existing = InventoryTransaction::where('request_key', $payload['request_key'])->first();
                if ($existing) {
                    $this->assertReplayMatches($existing, $payload, $ingredient->id);
                    return $existing;
                }
            }

            $expiry = $payload['expiry_date'] ?? null;
            if (!$expiry || $expiry <= InventoryLot::today()) {
                throw ValidationException::withMessages(['expiry_date' => 'HSD là bắt buộc và phải sau ngày hiện tại.']);
            }
            $lot = $this->lots->create($ingredient, $qty, $expiry, [
                'stock_import_item_id' => $payload['stock_import_item_id'] ?? null,
                'supplier_lot_code' => $payload['supplier_lot_code'] ?? null,
                'received_at' => $payload['received_at'] ?? now(),
            ]);

            $ingredient->update([
                'quantity_in_stock' => $after,
                'import_price'      => (float) $payload['unit_price'],
                'import_date'       => Carbon::now('Asia/Ho_Chi_Minh')->toDateString(),
                'updated_at'        => now(),
            ]);

            $transaction = $this->writeTransaction([
                'ingredient_id' => $ingredient->id,
                'type'          => 'IMPORT',
                'quantity'      => $qty,
                'unit_price'    => (float) $payload['unit_price'],
                'stock_before'  => $before,
                'stock_after'   => $after,
                'reference_type'=> $payload['reference_type'] ?? null,
                'reference_id'  => $payload['reference_id']   ?? null,
                'performed_by'  => $performedBy,
                'note'          => $payload['note'] ?? null,
                'request_key'   => $payload['request_key'] ?? (string) Str::uuid(),
                'transacted_at' => now(),
            ]);
            $this->lots->record($transaction, [$lot->id => ['quantity' => $qty]]);

            return $transaction;
        });
    }

    /* =====================================================================
     * 2. DECREASE STOCK (xuất kho / WASTE)
     * =====================================================================
     */

    /**
     * Trừ tồn kho cho 1 ingredient.
     *
     * @param array{
     *   ingredient_id:int,
     *   quantity:float,
     *   type:string,            // EXPORT | WASTE
     *   note?:string,
     *   reference_type?:string,
     *   reference_id?:int,
     *   request_key?:string|null
     * } $payload
     */
    public function decreaseStock(array $payload, int $performedBy): InventoryTransaction
    {
        return DB::transaction(function () use ($payload, $performedBy) {
            $this->assertStockKeys($payload, ['ingredient_id', 'quantity', 'type']);
            $type = $payload['type'];
            if (!in_array($type, ['EXPORT', 'WASTE'], true)) {
                throw ValidationException::withMessages(['type' => 'Loại xuất kho không hợp lệ.']);
            }
            $ingredient = $this->lockIngredient((int) $payload['ingredient_id']);
            $before = (int) $ingredient->quantity_in_stock;
            $qty = $this->integerQuantity($payload['quantity'], 'quantity');
            if ($qty <= 0) {
                throw ValidationException::withMessages(['quantity' => 'Số lượng xuất phải > 0.']);
            }
            if (!empty($payload['request_key'])) {
                $existing = InventoryTransaction::where('request_key', $payload['request_key'])->first();
                if ($existing) {
                    $this->assertReplayMatches($existing, $payload, $ingredient->id);
                    return $existing;
                }
            }
            $after = $before - $qty;
            if ($after < 0) {
                throw ValidationException::withMessages([
                    'quantity' => sprintf('Không đủ tồn kho (hiện có %d %s).', $before, $ingredient->unit),
                ]);
            }

            $movements = $this->lots->take($ingredient, $qty, $payload);

            $ingredient->update([
                'quantity_in_stock' => $after,
                'updated_at'        => now(),
            ]);

            $transaction = $this->writeTransaction([
                'ingredient_id' => $ingredient->id,
                'type'          => $type,
                'quantity'      => -$qty,
                'reason_code'   => $payload['reason_code'] ?? null,
                'unit_price'    => (float) $ingredient->import_price,
                'stock_before'  => $before,
                'stock_after'   => $after,
                'reference_type'=> $payload['reference_type'] ?? null,
                'reference_id'  => $payload['reference_id']   ?? null,
                'performed_by'  => $performedBy,
                'note'          => $payload['note'] ?? null,
                'request_key'   => $payload['request_key'] ?? (string) Str::uuid(),
                'transacted_at' => now(),
            ]);
            $this->lots->record($transaction, $movements);

            return $transaction;
        });
    }

    /* =====================================================================
     * 3. ADJUST STOCK (điều chỉnh tới giá trị tuyệt đối)
     * =====================================================================
     */

    /**
     * Đặt tồn kho về 1 giá trị tuyệt đối (kiểm kê hoặc thủ công).
     *
     * @param array{
     *   ingredient_id:int,
     *   expected_stock:float,    // số lượng thực tế
     *   note?:string,
     *   reference_type?:string,
     *   reference_id?:int
     * } $payload
     */
    public function adjustStock(array $payload, int $performedBy): InventoryTransaction
    {
        return DB::transaction(function () use ($payload, $performedBy) {
            $this->assertStockKeys($payload, ['ingredient_id', 'expected_stock']);
            $ingredient = $this->lockIngredient((int) $payload['ingredient_id']);
            $before = (int) $ingredient->quantity_in_stock;
            $after = $this->integerQuantity($payload['expected_stock'], 'expected_stock');
            if ($after < 0) {
                throw ValidationException::withMessages(['expected_stock' => 'Tồn kho sau điều chỉnh không được âm.']);
            }
            if ($after > 9_999_999_999_99) {
                throw ValidationException::withMessages(['expected_stock' => 'Vượt giới hạn lưu trữ.']);
            }

            // BR-INV-05: optimistic concurrency — nếu caller truyền `current_stock_check`
            // (số tồn họ đọc trước khi gửi), phải khớp DB. Mặc định KHÔNG check
            // (cho service nội bộ như stocktake).
            if (isset($payload['current_stock_check'])) {
                $expectedBefore = $this->integerQuantity($payload['current_stock_check'], 'current_stock_check');
                if ($before !== $expectedBefore) {
                    throw ValidationException::withMessages([
                        'expected_stock' => 'Tồn kho đã thay đổi. Hãy làm mới và kiểm kê lại.',
                    ]);
                }
            }

            $change = $after - $before;
            $movements = $payload['lot_movements'] ?? [];
            if ($movements !== []) {
                $lots = InventoryLot::where('ingredient_id', $ingredient->id)->whereKey(array_keys($movements))
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                if ($lots->count() !== count($movements) || array_sum($movements) !== $change) {
                    throw ValidationException::withMessages(['quantity' => 'Điều chỉnh kho phải khớp với các lô hàng.']);
                }
                foreach ($movements as $lotId => $quantity) {
                    $lot = $lots->get($lotId);
                    if ($lot->quantity_remaining + $quantity < 0) {
                        throw ValidationException::withMessages(['quantity' => 'Số lượng vượt tồn còn lại của lô.']);
                    }
                    $lot->increment('quantity_remaining', $quantity);
                }
            } elseif ($change !== 0 && ($payload['reference_type'] ?? null) !== 'order_item_restore'
                && $this->lots->unassigned($ingredient) !== $before) {
                throw ValidationException::withMessages([
                    'expected_stock' => 'Tồn đếm lệch tồn hệ thống. Hãy điều chỉnh theo từng lô trong Kho hàng trước khi chốt sổ.',
                ]);
            }

            $ingredient->update([
                'quantity_in_stock' => $after,
                'updated_at'        => now(),
            ]);

            $transaction = $this->writeTransaction([
                'ingredient_id' => $ingredient->id,
                'type'          => 'ADJUSTMENT',
                'quantity'      => $change,
                'unit_price'    => (float) $ingredient->import_price,
                'stock_before'  => $before,
                'stock_after'   => $after,
                'reference_type'=> $payload['reference_type'] ?? null,
                'reference_id'  => $payload['reference_id']   ?? null,
                'performed_by'  => $performedBy,
                'note'          => $payload['note'] ?? 'Điều chỉnh thủ công',
                'request_key'   => $payload['request_key'] ?? (string) Str::uuid(),
                'transacted_at' => now(),
            ]);
            $this->lots->record($transaction, array_map(fn ($quantity) => ['quantity' => $quantity], $movements));

            return $transaction;
        });
    }

    /* =====================================================================
     * 4. CONFIRM STOCK IMPORT (DRAFT → CONFIRMED)
     * =====================================================================
     */

    /**
     * Xác nhận phiếu nhập. Gọi đúng 1 lần.
     *
     *  - Nếu phiếu đã CONFIRMED → trả về không tạo thêm transactions (idempotent).
     *  - Nếu CANCELLED → 422.
     *
     * @return StockImport
     */
    public function confirmImport(StockImport $import, int $performedBy, Carbon $receivedAt): StockImport
    {
        return DB::transaction(function () use ($import, $performedBy, $receivedAt) {
            // Khóa cùng trang sổ mà bếp dùng khi chốt để phiếu không chen vào sau giờ đếm.
            DB::table('daily_stock_sheets')->orderByDesc('business_date')->lockForUpdate()->first();
            $purchaseOrder = null;
            if ($import->purchase_order_id) {
                /** @var PurchaseOrder $purchaseOrder */
                $purchaseOrder = PurchaseOrder::lockForUpdate()->findOrFail($import->purchase_order_id);
            }

            /** @var StockImport $locked */
            $locked = StockImport::lockForUpdate()->findOrFail($import->id);
            if ($locked->status === StockImport::STATUS_CONFIRMED) {
                return $locked; // Idempotent.
            }
            $latestCount = DB::table('daily_stock_sheets')->where('status', 'CLOSED')->orderByDesc('closed_at')->value('counted_at');
            if ($latestCount && $receivedAt->lessThanOrEqualTo(Carbon::parse($latestCount))) {
                throw ValidationException::withMessages(['received_at' => 'Hàng nhận trước hoặc đúng lần đếm đã chốt. Cần đối chiếu sổ trước khi ghi nhập.']);
            }

            if ($locked->status === StockImport::STATUS_CANCELLED) {
                throw ValidationException::withMessages([
                    'status' => 'Phiếu nhập đã bị huỷ, không thể xác nhận.',
                ]);
            }
            if ($purchaseOrder && ! $purchaseOrder->canReceive()) {
                throw ValidationException::withMessages([
                    'status' => 'Yêu cầu chưa ở trạng thái có thể xác nhận nhập kho.',
                ]);
            }

            $date = max(InventoryLot::today(), $receivedAt->copy()->setTimezone(InventoryLot::TIMEZONE)->toDateString());
            $items = $locked->items()->with('ingredient')->orderBy('ingredient_id')->orderBy('id')->lockForUpdate()->get();
            foreach ($items as $line) {
                if ((int) $line->quantity === 0) continue;

                foreach ($this->receiptLots($line, $date) as $item) {
                    $this->increaseStock([
                        'ingredient_id'   => $item->ingredient_id,
                        'quantity'        => (int) $item->quantity,
                        'unit_price'      => (float) $item->unit_price,
                        'stock_import_item_id' => $item->id,
                        'expiry_date' => $item->expiry_date->toDateString(),
                        'supplier_lot_code' => $item->supplier_lot_code,
                        'received_at' => $receivedAt->copy()->setTimezone(config('app.timezone')),
                        'note'            => sprintf('Phiếu nhập %s', $locked->code),
                        'reference_type'  => 'stock_import',
                        'reference_id'    => $locked->id,
                        'request_key'     => \Ramsey\Uuid\Uuid::uuid5(\Ramsey\Uuid\Uuid::NAMESPACE_DNS, sprintf('stock_import:%d:item:%d', $locked->id, $item->id))->toString(),
                    ], $performedBy);
                }
            }

            $locked->update([
                'status'       => StockImport::STATUS_CONFIRMED,
                'confirmed_by' => $performedBy,
                'confirmed_at' => now(),
                'received_at' => $receivedAt,
            ]);

            if ($purchaseOrder) {
                $purchaseOrder->update([
                    'status' => PurchaseOrder::STATUS_RECEIVED,
                    'received_by' => $performedBy,
                    'received_at' => $receivedAt,
                ]);
            }

            Log::info('stock_import.confirmed', [
                'code' => $locked->code, 'by' => $performedBy,
                'items' => $locked->items()->count(),
            ]);

            return $locked->fresh('items', 'confirmer');
        });
    }

    /** Split a checked purchase line into individually returnable receipt lines. */
    private function receiptLots(StockImportItem $line, string $date): array
    {
        $splits = $line->lot_splits ?? [];
        $expiries = $splits === [] ? [$line->expiry_date?->toDateString()] : array_map(fn ($split) => $split['expiry_date'] ?? null, $splits);
        foreach ($expiries as $expiry) {
            if (!$expiry || $expiry <= $date) {
                throw ValidationException::withMessages([
                    'expiry_date' => sprintf('%s: mỗi lô nhập kho phải có HSD sau ngày hiện tại và ngày nhận hàng.', $line->ingredient?->name ?? $line->ingredient_id),
                ]);
            }
        }
        if ($splits === []) return [$line];

        $lots = [];
        foreach ($splits as $index => $split) {
            $accepted = (int) $split['purchase_quantity'];
            $item = $index === 0 ? $line : $line->replicate(['purchase_order_item_id']);
            $rejected = $index === 0 ? (int) $line->rejected_purchase_quantity : 0;
            $item->fill([
                'receipt_parent_item_id' => $index === 0 ? null : $line->id,
                'lot_splits' => null,
                'purchase_quantity' => $accepted,
                'quantity' => $accepted * (int) $line->conversion_quantity,
                'delivered_purchase_quantity' => $accepted + $rejected,
                'accepted_purchase_quantity' => $accepted,
                'rejected_purchase_quantity' => $rejected,
                'rejection_reason' => $index === 0 ? $line->rejection_reason : null,
                'subtotal' => round($accepted * (float) $line->purchase_unit_price, 2),
                'expiry_date' => $split['expiry_date'],
                'supplier_lot_code' => $split['supplier_lot_code'] ?? null,
            ])->save();
            $lots[] = $item;
        }

        return $lots;
    }

    /* =====================================================================
     * 5. COMPLETE STOCKTAKE (OPEN → COMPLETED)
     * =====================================================================
     */

    /**
     * Hoàn tất kiểm kê đột xuất như một bản đối chiếu; sổ ngày mới là nguồn tồn thực tế.
     *
     *  - Nếu đã COMPLETED → trả về không tạo thêm (idempotent).
     *  - Nếu CANCELLED → 422.
     *
     * @return Stocktake
     */
    public function completeStocktake(Stocktake $stocktake, int $performedBy): Stocktake
    {
        return DB::transaction(function () use ($stocktake, $performedBy) {
            /** @var Stocktake $locked */
            $locked = Stocktake::lockForUpdate()->findOrFail($stocktake->id);
            if ($locked->status === Stocktake::STATUS_COMPLETED) {
                return $locked;
            }
            if ($locked->status === Stocktake::STATUS_CANCELLED) {
                throw ValidationException::withMessages([
                    'status' => 'Đợt kiểm kê đã bị huỷ, không thể hoàn tất.',
                ]);
            }

            $totalValue = 0;
            foreach ($locked->items()->lockForUpdate()->get() as $row) {
                /** @var StocktakeItem $row */
                $ingredient = $this->lockIngredient((int) $row->ingredient_id);
                $difference = (int) $row->actual_qty - (int) $ingredient->quantity_in_stock;
                $value = round($difference * (float) $ingredient->import_price, 2);
                $row->update([
                    'system_qty' => (int) $ingredient->quantity_in_stock,
                    'difference_qty' => $difference,
                    'unit_cost' => (float) $ingredient->import_price,
                    'difference_value' => $value,
                ]);
                $totalValue += $value;
            }

            $locked->update([
                'status'                 => Stocktake::STATUS_COMPLETED,
                'completed_by'           => $performedBy,
                'completed_at'           => now(),
                'total_difference_value' => $totalValue,
            ]);

            Log::info('stocktake.completed', [
                'code' => $locked->code, 'by' => $performedBy,
                'items' => $locked->items()->count(),
                'total_value' => $totalValue,
            ]);

            return $locked->fresh('items', 'completer');
        });
    }

    /* =====================================================================
     *  INTERNAL HELPERS
     * =====================================================================
     */

    /** Khoá 1 ingredient row để chống race condition. */
    private function lockIngredient(int $id): Ingredient
    {
        $i = Ingredient::lockForUpdate()->find($id);
        if (!$i) {
            throw (new ModelNotFoundException())->setModel(Ingredient::class, [$id]);
        }
        return $i;
    }

    private function guardOverflow(int $quantity): int
    {
        if ($quantity > 9_999_999_999) {
            throw ValidationException::withMessages(['quantity' => 'Vượt giới hạn lưu trữ.']);
        }
        return $quantity;
    }

    /** Ghi 1 row inventory_transactions. */
    private function writeTransaction(array $data): InventoryTransaction
    {
        $id = InventoryTransaction::insertGetId(array_merge($data, [
            'created_at' => now(),
            'updated_at' => now(),
        ]));
        return InventoryTransaction::findOrFail($id);
    }

    /** Assert các field bắt buộc có mặt. */
    private function assertStockKeys(array $payload, array $required): void
    {
        foreach ($required as $key) {
            if (!array_key_exists($key, $payload)) {
                throw ValidationException::withMessages([
                    $key => "Thiếu trường bắt buộc: {$key}",
                ]);
            }
        }
    }

    /** Idempotency: nếu request_key đã được dùng → payload phải khớp bản gốc, nếu không → 409. */
    private function assertReplayMatches(InventoryTransaction $existing, array $payload, int $ingredientId): void
    {
        $matches = (int) $existing->ingredient_id === $ingredientId
            && (string) ($existing->note ?? '') === (string) ($payload['note'] ?? '');
        if (isset($payload['expected_stock'])) {
            $matches = $matches && $existing->type === 'ADJUSTMENT'
                && (int) $existing->stock_after === (int) $payload['expected_stock'];
        } else {
            $matches = $matches && $existing->type === ($payload['type'] ?? 'IMPORT')
                && abs((int) $existing->quantity) === (int) $payload['quantity'];
        }

        if (isset($payload['lot_id'])) {
            $matches = $matches && $existing->lots()->whereKey($payload['lot_id'])->exists();
        }

        if (!$matches) {
            // 409 Conflict: cùng request_key nhưng payload khác → client phải đổi key.
            abort(409, 'Mã yêu cầu đã được sử dụng. Hãy đóng và lập phiếu mới.');
        }
    }

    private function integerQuantity(mixed $value, string $field): int
    {
        if (! is_numeric($value) || (float) $value !== (float) (int) $value) {
            throw ValidationException::withMessages([$field => 'Số lượng phải là số nguyên.']);
        }

        return (int) $value;
    }
}
