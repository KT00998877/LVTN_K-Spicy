<?php

namespace Tests\Feature;

use App\Models\{Ingredient, InventoryLot, InventoryTransaction, MenuItem, Order, OrderItem, StockImport, User};
use App\Services\{CartStockService, InventoryLotService};
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InventoryLotFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_kitchen_splits_fefo_and_leaves_a_short_order_pending_even_with_legacy_override(): void
    {
        $this->travelTo(Carbon::parse('2026-12-04 14:00:00', InventoryLot::TIMEZONE));
        $this->seed(DatabaseSeeder::class);
        $ingredient = $this->ingredient(30);
        $lots = app(InventoryLotService::class);
        $expired = $lots->create($ingredient, 8, '2026-12-04');
        $locked = $lots->create($ingredient, 5, '2026-12-05', ['locked_at' => now()]);
        $soon = $lots->create($ingredient, 3, '2026-12-06');
        $later = $lots->create($ingredient, 7, '2026-12-20');

        $kitchen = $this->staff('KITCHEN');
        $order = Order::create(['code' => 'LOT-SAFE', 'order_type' => 'DINE_IN', 'status' => 'PENDING', 'placed_at' => now()]);
        $menu = MenuItem::where('slug', 'mi-cay-bo-nho')->firstOrFail();
        $item = $this->dish($order, $menu, $ingredient, 5);
        $url = fn ($item) => "/api/staff/kitchen/items/{$order->id}/{$item->id}/status";
        $this->actingAs($kitchen)->patchJson($url($item), ['status' => 'READY'])->assertOk();

        $this->assertSame(8, $expired->fresh()->quantity_remaining);
        $this->assertSame(5, $locked->fresh()->quantity_remaining);
        $this->assertSame(0, $soon->fresh()->quantity_remaining);
        $this->assertSame(5, $later->fresh()->quantity_remaining);
        $this->assertSame(25, $ingredient->fresh()->quantity_in_stock);
        $transaction = InventoryTransaction::where('reference_type', 'order_item')->where('reference_id', $item->id)->firstOrFail();
        $this->assertSame([$soon->id => -3, $later->id => -2],
            $transaction->lots->pluck('pivot.quantity', 'id')->sortKeys()->map(fn ($quantity) => (int) $quantity)->all());

        $next = $this->dish($order, $menu, $ingredient, 6);
        $this->patchJson($url($next), ['status' => 'READY', 'allow_shortage' => true])
            ->assertConflict()->assertJsonPath('shortages.0.available', 5);
        $this->assertSame('PENDING', $next->fresh()->status);
        $this->assertDatabaseMissing('inventory_transactions', ['reference_type' => 'order_item', 'reference_id' => $next->id]);
        $this->assertSame(25, $ingredient->fresh()->quantity_in_stock);

        try {
            app(CartStockService::class)->assertAvailable([$ingredient->id => 6]);
            $this->fail('Đơn mới không được dùng lô hết hạn, bị khóa hoặc tồn chưa xác minh.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cart', $e->errors());
        }
    }

    public function test_lot_lock_audit_reconciliation_expiration_and_waste(): void
    {
        $this->travelTo(Carbon::parse('2026-12-04 23:55:00', InventoryLot::TIMEZONE));
        $this->seed(DatabaseSeeder::class);
        $ingredient = $this->ingredient(10);
        $api = '/api/staff/dashboard/stock-lots';
        $this->actingAs($this->staff('KITCHEN'))->getJson($api)->assertForbidden();
        $this->actingAs($this->staff('MANAGER'));
        $data = [
            'ingredient_id' => $ingredient->id, 'quantity' => 4, 'expiry_date' => '2026-12-05',
            'reason' => 'Đối chiếu nhãn lon', 'request_key' => (string) Str::uuid(),
        ];
        $code = $this->postJson("$api/reconcile", $data)->assertCreated()->json('data.code');
        $this->postJson("$api/reconcile", $data)->assertOk()->assertJsonPath('data.code', $code);
        $this->postJson("$api/reconcile", [...$data, 'quantity' => 3])->assertConflict();
        $lot = InventoryLot::where('code', $code)->firstOrFail();
        $this->assertSame(10, $ingredient->fresh()->quantity_in_stock);
        $this->getJson("$api?status=expiring")->assertOk()
            ->assertJsonPath('data.0.code', $code)
            ->assertJsonPath('data.0.days_until_expiry', 1)
            ->assertJsonPath('data.0.expiry_status', 'expiring');
        $this->patchJson("$api/{$lot->id}/lock", ['locked' => true, 'reason' => 'Kiểm tra bao bì'])->assertOk();
        $this->getJson("$api?status=locked")->assertOk()
            ->assertJsonPath('data.0.code', $code)
            ->assertJsonPath('data.0.expiry_status', 'expiring');
        $this->assertSame([], app(InventoryLotService::class)->available([$ingredient->id]));
        $this->patchJson("$api/{$lot->id}/lock", ['locked' => false, 'reason' => 'Đã kiểm tra'])->assertOk();
        $this->assertSame([$ingredient->id => 4], app(InventoryLotService::class)->available([$ingredient->id]));
        $this->travel(5)->minutes();
        $this->assertSame([], app(InventoryLotService::class)->available([$ingredient->id]));
        $this->getJson("$api?status=expired")->assertOk()
            ->assertJsonPath('data.0.code', $code)
            ->assertJsonPath('data.0.days_until_expiry', 0)
            ->assertJsonPath('data.0.expiry_status', 'expired');
        $this->travel(1)->day();
        $this->getJson("$api?status=expired")->assertOk()->assertJsonPath('data.0.days_until_expiry', -1);
        $this->patchJson("$api/{$lot->id}/lock", ['locked' => false, 'reason' => 'Không hợp lệ'])->assertUnprocessable();

        $waste = [
            'lot_id' => $lot->id, 'ingredient_id' => $ingredient->id, 'quantity' => 2,
            'type' => 'WASTE', 'reason_code' => 'EXPIRED', 'note' => 'Đã hủy 2 lon', 'request_key' => (string) Str::uuid(),
        ];
        $this->postJson('/api/staff/dashboard/inventory-transactions', $waste)->assertCreated();
        $this->postJson('/api/staff/dashboard/inventory-transactions', $waste)->assertOk();
        $this->assertSame(8, $ingredient->fresh()->quantity_in_stock);
        $this->assertSame(2, $lot->fresh()->quantity_remaining);
        $this->getJson("$api/{$lot->id}/history")->assertOk()
            ->assertJsonPath('movements.data.0.quantity', -2)
            ->assertJsonPath('audit.0.action', 'UNLOCK')
            ->assertJsonPath('audit.1.action', 'LOCK');
    }

    public function test_existing_manual_draft_generates_lot_only_after_a_valid_expiry_is_saved(): void
    {
        $this->travelTo(Carbon::parse('2026-12-04 13:00:00', InventoryLot::TIMEZONE));
        $this->seed(DatabaseSeeder::class);
        $manager = $this->staff('MANAGER');
        $this->actingAs($manager);
        $ingredient = $this->ingredient(0);
        $before = $ingredient->quantity_in_stock;
        $imports = '/api/staff/manager/stock-imports';
        $draft = [
            'imported_at' => '2026-12-04',
            'items' => [['ingredient_id' => $ingredient->id, 'quantity' => 5, 'unit_price' => 10000]],
        ];
        $import = StockImport::create([
            'code' => 'LEGACY-DRAFT', 'status' => StockImport::STATUS_DRAFT,
            'imported_by' => $manager->id, 'imported_at' => $draft['imported_at'], 'total_cost' => 50000,
        ]);
        $import->items()->create($draft['items'][0] + ['unit' => $ingredient->unit, 'subtotal' => 50000]);
        $id = $import->id;
        $receipt = ['received_at' => '2026-12-04 12:59:59'];
        $this->postJson("$imports/$id/confirm", $receipt)->assertUnprocessable()->assertJsonValidationErrors('expiry_date');
        $this->assertSame($before, $ingredient->fresh()->quantity_in_stock);
        $this->assertDatabaseMissing('inventory_lots', ['ingredient_id' => $ingredient->id]);

        $draft['items'][0]['expiry_date'] = '2026-12-05';
        $this->patchJson("$imports/$id", $draft)->assertOk();
        $code = $this->postJson("$imports/$id/confirm", $receipt)->assertOk()->json('data.items.0.lot_code');
        $this->postJson("$imports/$id/confirm", $receipt)->assertOk()->assertJsonPath('data.items.0.lot_code', $code);
        $this->assertDatabaseHas('inventory_lots', ['code' => $code, 'ingredient_id' => $ingredient->id, 'quantity_remaining' => 5]);
        $this->assertSame($before + 5, $ingredient->fresh()->quantity_in_stock);
    }

    public function test_damaged_waste_reduces_only_the_selected_lot_and_updates_actual_stock(): void
    {
        $this->seed(DatabaseSeeder::class);
        $ingredient = $this->ingredient(12);
        $lots = app(InventoryLotService::class);
        $first = $lots->create($ingredient, 7, now(InventoryLot::TIMEZONE)->addDays(2)->toDateString());
        $damaged = $lots->create($ingredient, 5, now(InventoryLot::TIMEZONE)->addDays(4)->toDateString());
        $request = [
            'lot_id' => $damaged->id, 'ingredient_id' => $ingredient->id, 'quantity' => 3,
            'type' => 'WASTE', 'reason_code' => 'DAMAGED', 'note' => 'Rau dập',
            'request_key' => (string) Str::uuid(),
        ];

        $this->actingAs($this->staff('MANAGER'))->postJson('/api/staff/dashboard/inventory-transactions', $request)
            ->assertCreated()->assertJsonPath('data.reason_code', 'DAMAGED');
        $this->assertSame(7, $first->fresh()->quantity_remaining);
        $this->assertSame(2, $damaged->fresh()->quantity_remaining);
        $this->assertSame(9, $ingredient->fresh()->quantity_in_stock);
        $this->getJson("/api/staff/dashboard/stock-lots/{$damaged->id}/history")->assertOk()
            ->assertJsonPath('movements.data.0.quantity', -3);
    }

    private function ingredient(int $stock): Ingredient
    {
        return Ingredient::create([
            'code' => 'LOT-TEST', 'name' => 'Nguyên liệu kiểm thử', 'unit' => 'g',
            'quantity_in_stock' => $stock,
        ]);
    }

    private function staff(string $role): User
    {
        return User::whereHas('roles', fn ($query) => $query->where('code', $role))->firstOrFail();
    }

    private function dish(Order $order, MenuItem $menu, Ingredient $ingredient, int $quantity): OrderItem
    {
        $item = $order->items()->create([
            'menu_item_id' => $menu->id, 'item_name' => $menu->name, 'quantity' => 1,
            'unit_price' => $menu->price, 'subtotal' => $menu->price, 'status' => 'PENDING',
        ]);
        $item->forceFill([
            'recipe_snapshot' => [['ingredient_id' => $ingredient->id, 'quantity' => $quantity]],
            'recipe_captured_at' => now(),
        ])->save();

        return $item;
    }
}
