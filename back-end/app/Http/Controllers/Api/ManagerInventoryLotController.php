<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{AuditLog, Ingredient, InventoryLot};
use App\Services\{AuditLogService, InventoryLotService, InventoryService};
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManagerInventoryLotController extends Controller
{
    public function __construct(private readonly InventoryLotService $lots, private readonly AuditLogService $audit) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
            'ingredient_id' => ['nullable', 'integer', 'exists:ingredients,id'],
            'status' => ['nullable', 'in:usable,expiring,locked,expired,empty'],
        ]);
        $localDate = now(InventoryLot::TIMEZONE)->toImmutable()->startOfDay();
        $today = $localDate->toDateString();
        $warning = $localDate->addDays(InventoryLot::WARNING_DAYS)->toDateString();
        $query = InventoryLot::with(['ingredient', 'stockImportItem.stockImport', 'locker']);
        if ($request->filled('ingredient_id')) $query->where('ingredient_id', $filters['ingredient_id']);
        if ($request->filled('q')) {
            $term = '%'.trim($filters['q']).'%';
            $query->where(fn ($q) => $q->where('code', 'like', $term)->orWhere('supplier_lot_code', 'like', $term)
                ->orWhereHas('ingredient', fn ($q) => $q->where('name', 'like', $term)->orWhere('code', 'like', $term)));
        }
        match ($filters['status'] ?? null) {
            'usable' => $query->usable($today),
            'expiring' => $query->usable($today)->whereDate('expiry_date', '<=', $warning),
            'locked' => $query->whereNotNull('locked_at')->whereDate('expiry_date', '>', $today)->where('quantity_remaining', '>', 0),
            'expired' => $query->whereDate('expiry_date', '<=', $today)->where('quantity_remaining', '>', 0),
            'empty' => $query->where('quantity_remaining', 0),
            default => $query,
        };

        $page = $query->orderByRaw('CASE WHEN quantity_remaining = 0 THEN 1 ELSE 0 END')
            ->orderBy('expiry_date')->orderBy('received_at')->orderBy('id')->paginate(20);

        $expiringCount = InventoryLot::usable($today)->whereDate('expiry_date', '<=', $warning)
            ->when($request->filled('ingredient_id'), fn ($q) => $q->where('ingredient_id', $filters['ingredient_id']))
            ->count();

        return response()->json($page->through(fn (InventoryLot $lot) => $this->present($lot, $localDate))->toArray()
            + ['expiring_count' => $expiringCount]);
    }

    public function history(int $id): JsonResponse
    {
        $lot = InventoryLot::findOrFail($id);
        $movements = $lot->transactions()->with('performer:id,name')->orderByDesc('inventory_transactions.id')->paginate(20);
        $audit = AuditLog::where('entity_type', 'inventory_lot')->where('entity_id', $id)
            ->with('actor:id,name')->orderByDesc('id')->limit(20)->get();

        return response()->json([
            'movements' => $movements->through(fn ($movement) => [
                'id' => $movement->id,
                'type' => $movement->type,
                'quantity' => (int) $movement->pivot->quantity,
                'note' => $movement->note,
                'at' => $movement->transacted_at?->toIso8601String(),
                'actor' => $movement->performer?->name,
            ]),
            'audit' => $audit->map(fn ($entry) => [
                'id' => $entry->id,
                'action' => $entry->action,
                'reason' => $entry->diff[0]['new'] ?? null,
                'actor' => $entry->actor?->name,
                'at' => $entry->created_at?->toIso8601String(),
            ]),
        ]);
    }

    public function setLock(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['locked' => ['required', 'boolean'], 'reason' => ['required', 'string', 'max:500']]);
        $lot = InventoryLot::findOrFail($id);

        DB::transaction(function () use ($lot, $data, $request) {
            Ingredient::lockForUpdate()->findOrFail($lot->ingredient_id);
            $locked = InventoryLot::lockForUpdate()->findOrFail($lot->id);
            if ($locked->expiry_date->toDateString() <= InventoryLot::today() || $locked->quantity_remaining === 0) {
                throw ValidationException::withMessages(['lot' => 'Chỉ khóa hoặc mở khóa lô còn hạn và còn hàng.']);
            }
            if ((bool) $locked->locked_at === (bool) $data['locked']) return;

            $locked->update([
                'locked_at' => $data['locked'] ? now() : null,
                'locked_by' => $data['locked'] ? $request->user()->id : null,
                'lock_reason' => $data['locked'] ? $data['reason'] : null,
            ]);
            $this->audit->record('inventory_lot', $locked->id, $data['locked'] ? 'LOCK' : 'UNLOCK',
                $request->user()->id, [['field' => 'reason', 'old' => null, 'new' => $data['reason']]]);
        }, 3);

        return response()->json(['success' => true]);
    }

    public function reconcile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ingredient_id' => ['required', 'integer', 'exists:ingredients,id'],
            'quantity' => ['required', 'integer', 'min:1', 'max:9999999999'],
            'expiry_date' => ['required', 'date_format:Y-m-d'],
            'supplier_lot_code' => ['nullable', 'string', 'max:60'],
            'reason' => ['required', 'string', 'max:500'],
            'request_key' => ['required', 'uuid'],
        ]);

        return DB::transaction(function () use ($data, $request) {
            $ingredient = Ingredient::lockForUpdate()->findOrFail($data['ingredient_id']);
            $existing = InventoryLot::where('reconciliation_key', $data['request_key'])->first();
            if ($existing) {
                $audit = AuditLog::where('entity_type', 'inventory_lot')->where('entity_id', $existing->id)
                    ->where('action', 'RECONCILE')->firstOrFail();
                abort_unless((int) ($audit->diff[1]['new'] ?? 0) === (int) $data['quantity']
                    && ($audit->diff[0]['new'] ?? null) === $data['reason']
                    && $existing->ingredient_id === $ingredient->id
                    && $existing->expiry_date->toDateString() === $data['expiry_date']
                    && $existing->supplier_lot_code === ($data['supplier_lot_code'] ?? null), 409, 'Mã yêu cầu đã được sử dụng.');

                return response()->json(['data' => ['code' => $existing->code]]);
            }
            if ((int) $data['quantity'] > $this->lots->unassigned($ingredient)) {
                throw ValidationException::withMessages(['quantity' => 'Số lượng vượt phần tồn chưa xác minh. Hãy tải lại dữ liệu kho.']);
            }
            $lot = $this->lots->create($ingredient, (int) $data['quantity'], $data['expiry_date'], [
                'supplier_lot_code' => $data['supplier_lot_code'] ?? null,
                'reconciliation_key' => $data['request_key'],
            ]);
            $this->audit->record('inventory_lot', $lot->id, 'RECONCILE', $request->user()->id, [
                ['field' => 'reason', 'old' => null, 'new' => $data['reason']],
                ['field' => 'quantity', 'old' => 0, 'new' => (int) $data['quantity']],
            ]);

            return response()->json(['data' => ['code' => $lot->code]], 201);
        }, 3);
    }

    public function adjust(Request $request, int $id, InventoryService $inventory): JsonResponse
    {
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:0', 'max:9999999999'],
            'expected_quantity' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $lot = InventoryLot::findOrFail($id);
        DB::transaction(function () use ($lot, $data, $request, $inventory) {
            $ingredient = Ingredient::lockForUpdate()->findOrFail($lot->ingredient_id);
            $locked = InventoryLot::lockForUpdate()->findOrFail($lot->id);
            if ($locked->quantity_remaining === (int) $data['quantity']) return;
            abort_unless($locked->quantity_remaining === (int) $data['expected_quantity'], 409, 'Tồn lô đã thay đổi. Hãy tải lại và đếm lại.');
            $change = (int) $data['quantity'] - $locked->quantity_remaining;
            $inventory->adjustStock([
                'ingredient_id' => $ingredient->id,
                'expected_stock' => (int) $ingredient->quantity_in_stock + $change,
                'lot_movements' => [$locked->id => $change],
                'reference_type' => 'inventory_lot',
                'reference_id' => $locked->id,
                'note' => $data['reason'],
            ], $request->user()->id);
        }, 3);

        return response()->json(['success' => true]);
    }

    private function present(InventoryLot $lot, CarbonImmutable $localDate): array
    {
        $expiry = $lot->expiry_date->toDateString();
        $daysUntilExpiry = (int) $localDate->diffInDays(CarbonImmutable::parse($expiry, InventoryLot::TIMEZONE), false);
        $expiryStatus = match (true) {
            $daysUntilExpiry <= 0 => 'expired',
            $daysUntilExpiry <= InventoryLot::WARNING_DAYS => 'expiring',
            default => 'usable',
        };
        $status = match (true) {
            $lot->quantity_remaining === 0 => 'empty',
            $expiryStatus === 'expired' => 'expired',
            (bool) $lot->locked_at => 'locked',
            default => $expiryStatus,
        };

        return [
            'id' => $lot->id,
            'code' => $lot->code,
            'supplier_lot_code' => $lot->supplier_lot_code,
            'ingredient_id' => $lot->ingredient_id,
            'ingredient_name' => $lot->ingredient->name,
            'unit' => $lot->ingredient->unit,
            'import_code' => $lot->stockImportItem?->stockImport?->code,
            'purchase_order_id' => $lot->stockImportItem?->stockImport?->purchase_order_id,
            'expiry_date' => $expiry,
            'days_until_expiry' => $daysUntilExpiry,
            'expiry_status' => $expiryStatus,
            'quantity_remaining' => $lot->quantity_remaining,
            'status' => $status,
            'locked_by' => $lot->locker?->name,
            'locked_at' => $lot->locked_at?->toIso8601String(),
            'lock_reason' => $lot->lock_reason,
        ];
    }
}
