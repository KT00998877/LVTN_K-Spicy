<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\StaffKitchenController;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\TableSession;
use App\Models\User;
use App\Services\NonKitchenItemService;
use App\Services\OnlineOrderService;
use App\Services\StaffOrderService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NonKitchenOrderItemTest extends TestCase
{
    use RefreshDatabase;

    public function test_coke_is_deducted_once_and_only_cooked_dishes_reach_kitchen(): void
    {
        $this->seed(DatabaseSeeder::class);

        $actor = User::firstOrFail();
        $order = Order::create([
            'code' => 'TEST-KITCHEN-1',
            'customer_id' => $actor->id,
            'order_type' => 'ONLINE',
            'status' => 'CONFIRMED',
            'placed_at' => now(),
        ]);
        $order->forceFill(['confirmed_at' => now()])->save();

        $coke = MenuItem::where('slug', 'coca-cola')->firstOrFail();
        $noodle = MenuItem::where('slug', 'mi-cay-bo-nho')->firstOrFail();
        $side = MenuItem::where('slug', 'kimbap-truyen-thong')->firstOrFail();
        $topping = MenuItem::where('slug', 'them-trung')->firstOrFail();
        $cokeItem = OrderItem::create([
            'order_id' => $order->id, 'menu_item_id' => $coke->id, 'item_name' => $coke->name,
            'unit_price' => $coke->price, 'quantity' => 2, 'subtotal' => 2 * $coke->price, 'status' => 'PENDING',
        ]);
        $noodleItem = OrderItem::create([
            'order_id' => $order->id, 'menu_item_id' => $noodle->id, 'item_name' => $noodle->name,
            'unit_price' => $noodle->price, 'quantity' => 1, 'subtotal' => $noodle->price, 'status' => 'PENDING',
        ]);
        $sideItem = OrderItem::create([
            'order_id' => $order->id, 'menu_item_id' => $side->id, 'item_name' => $side->name,
            'unit_price' => $side->price, 'quantity' => 1, 'subtotal' => $side->price, 'status' => 'PENDING',
        ]);
        $toppingItem = OrderItem::create([
            'order_id' => $order->id, 'menu_item_id' => $topping->id, 'item_name' => $topping->name,
            'unit_price' => $topping->price, 'quantity' => 1, 'subtotal' => $topping->price, 'status' => 'PENDING',
        ]);

        $stockBefore = DB::table('ingredients')->where('code', 'NL020')->value('quantity_in_stock');
        $service = app(NonKitchenItemService::class);
        $service->complete($cokeItem->load('menuItem.category'), $actor);
        $service->complete($cokeItem->fresh()->load('menuItem.category'), $actor);
        $service->complete($noodleItem->load('menuItem.category'), $actor);
        $service->complete($toppingItem->load('menuItem.category'), $actor);

        $this->assertSame('READY', $cokeItem->fresh()->status);
        $this->assertSame('PENDING', $noodleItem->fresh()->status);
        $this->assertSame('READY', $toppingItem->fresh()->status);
        $this->assertSame((int) $stockBefore - 2, (int) DB::table('ingredients')->where('code', 'NL020')->value('quantity_in_stock'));
        $this->assertCount(1, DB::table('inventory_transactions')->where('reference_type', 'order_item')->where('reference_id', $cokeItem->id)->get());

        $response = app(StaffKitchenController::class)->items(Request::create('/api/staff/kitchen/items'));
        $ids = collect($response->getData(true)['data'])->pluck('item.id')->all();
        $this->assertContains($noodleItem->id, $ids);
        $this->assertContains($sideItem->id, $ids);
        $this->assertNotContains($cokeItem->id, $ids);
        $this->assertNotContains($toppingItem->id, $ids);
    }

    public function test_table_soju_is_ready_when_added_but_payable_only_after_serving(): void
    {
        $this->seed(DatabaseSeeder::class);
        $waiter = User::where('email', 'waiter1@kspicy.com')->firstOrFail();
        $session = TableSession::create([
            'table_id' => DB::table('tables')->value('id'), 'waiter_id' => $waiter->id,
            'status' => 'OPEN', 'opened_at' => now(),
        ]);
        $order = Order::create([
            'code' => 'TEST-TABLE-1', 'waiter_id' => $waiter->id, 'table_session_id' => $session->id,
            'order_type' => 'DINE_IN', 'status' => 'PENDING', 'placed_at' => now(),
        ]);
        $soju = MenuItem::where('slug', 'soju-vi-tao')->firstOrFail();
        $before = (int) DB::table('ingredients')->where('code', 'NL046')->value('quantity_in_stock');

        $this->actingAs($waiter)->postJson("/api/staff/orders/{$order->id}/items", [
            'menu_item_id' => $soju->id, 'quantity' => 1,
        ])->assertCreated()
            ->assertJsonPath('data.items.0.status', 'READY')
            ->assertJsonPath('data.items.0.category_slug', 'do-uong')
            ->assertJsonPath('data.total_amount', 95000);

        $this->assertSame($before - 1, (int) DB::table('ingredients')->where('code', 'NL046')->value('quantity_in_stock'));
        $this->postJson("/api/staff/orders/{$order->id}/collect-payment", [
            'method' => 'CASH', 'expected_amount' => 95000, 'confirmed_received' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('order');
        $itemId = $order->items()->value('id');
        $this->patchJson("/api/staff/orders/{$order->id}/items/{$itemId}/status", ['status' => 'SERVED'])
            ->assertOk()->assertJsonPath('data.status', 'SERVED');
        $this->postJson("/api/staff/orders/{$order->id}/collect-payment", [
            'method' => 'CASH', 'expected_amount' => 95000, 'confirmed_received' => true,
        ])->assertOk()->assertJsonPath('data.status', 'COMPLETED');

        $this->assertSame($before - 1, (int) DB::table('ingredients')->where('code', 'NL046')->value('quantity_in_stock'));
    }

    public function test_kitchen_completion_notifies_shipper_only_after_the_last_dish(): void
    {
        $this->seed(DatabaseSeeder::class);
        $actor = User::firstOrFail();
        $shipper = User::whereHas('roles', fn ($query) => $query->where('code', 'SHIPPER'))->firstOrFail();
        $order = Order::create([
            'code' => 'TEST-KITCHEN-COMPLETE', 'customer_id' => $actor->id,
            'order_type' => 'ONLINE', 'status' => 'CONFIRMED', 'placed_at' => now(),
        ]);
        $order->forceFill(['confirmed_at' => now(), 'shipper_id' => $shipper->id])->save();
        $dish = MenuItem::where('slug', 'mi-cay-bo-nho')->firstOrFail();
        $itemData = [
            'menu_item_id' => $dish->id, 'item_name' => $dish->name,
            'unit_price' => $dish->price, 'quantity' => 1, 'subtotal' => $dish->price, 'status' => 'PENDING',
        ];
        $pending = $order->items()->create($itemData);
        $preparing = $order->items()->create($itemData);
        $service = app(StaffOrderService::class);
        $service->updateItemStatus($order->id, $preparing->id, 'PREPARING', null, $actor, true);
        $notification = ['deduplication_key' => "KITCHEN_READY:{$order->id}:{$shipper->id}"];

        $service->updateItemStatus($order->id, $pending->id, 'READY', null, $actor, true);
        $this->assertSame('READY', $pending->fresh()->status);
        $this->assertNotNull($pending->fresh()->inventory_deducted_at);
        $this->assertDatabaseMissing('notifications', $notification);
        $stockMovements = DB::table('inventory_transactions')->where('reference_type', 'order_item')
            ->where('reference_id', $preparing->id);
        $countBefore = $stockMovements->count();
        $this->assertGreaterThan(0, $countBefore);

        $service->updateItemStatus($order->id, $preparing->id, 'READY', null, $actor, true);
        $this->assertSame($countBefore, $stockMovements->count());
        $this->assertSame('READY_NOTIFY_SHIPPER', $order->fresh()->status);
        $this->assertDatabaseHas('notifications', $notification);
    }

    public function test_kitchen_completion_notifies_waiter_for_each_ready_dish(): void
    {
        $this->seed(DatabaseSeeder::class);
        $actor = User::firstOrFail();
        $waiter = User::whereHas('roles', fn ($query) => $query->where('code', 'WAITER'))->firstOrFail();
        $order = Order::create([
            'code' => 'TEST-TABLE-COMPLETE', 'waiter_id' => $waiter->id,
            'order_type' => 'DINE_IN', 'status' => 'PENDING', 'placed_at' => now(),
        ]);
        $dish = MenuItem::where('slug', 'mi-cay-bo-nho')->firstOrFail();
        $service = app(StaffOrderService::class);
        $service->addItem($order->id, ['menu_item_id' => $dish->id, 'quantity' => 1, 'spicy_level' => 0], $actor);
        $service->addItem($order->id, ['menu_item_id' => $dish->id, 'quantity' => 1, 'spicy_level' => 1], $actor);
        $item = $order->items()->firstOrFail();

        $service->updateItemStatus($order->id, $item->id, 'READY', null, $actor, true);

        $this->assertSame('PREPARING', $order->fresh()->status);
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $waiter->id,
            'deduplication_key' => "KITCHEN_ITEM_READY:{$order->id}:{$item->id}:{$waiter->id}",
        ]);
    }

    public function test_legacy_takeaway_dish_reaches_kitchen_after_confirmation(): void
    {
        $this->seed(DatabaseSeeder::class);
        $kitchen = User::whereHas('roles', fn ($query) => $query->where('code', 'KITCHEN'))->firstOrFail();
        $order = Order::create([
            'code' => 'LEGACY-TAKEAWAY-KITCHEN', 'order_type' => 'TAKEAWAY',
            'status' => 'PENDING', 'placed_at' => now(),
        ]);
        $dish = MenuItem::where('slug', 'mi-cay-bo-nho')->firstOrFail();
        $item = $order->items()->create([
            'menu_item_id' => $dish->id, 'item_name' => $dish->name,
            'unit_price' => $dish->price, 'quantity' => 1, 'subtotal' => $dish->price, 'status' => 'PENDING',
        ]);

        $this->actingAs($kitchen)->getJson('/api/staff/kitchen/items')->assertOk()->assertJsonCount(0, 'data');

        $order->forceFill(['confirmed_at' => now(), 'status' => 'CONFIRMED'])->save();
        $this->getJson('/api/staff/kitchen/items')->assertOk()->assertJsonPath('data.0.item.id', $item->id);
    }

    public function test_takeaway_drink_is_ready_and_deducted_on_confirmation(): void
    {
        $this->seed(DatabaseSeeder::class);
        $actor = User::firstOrFail();
        $order = Order::create([
            'code' => 'TEST-TAKEAWAY-1', 'customer_id' => $actor->id,
            'order_type' => 'TAKEAWAY', 'status' => 'PENDING', 'payment_method' => 'COD',
            'discount_amount' => 0,
            'recipient_name' => 'Khách thử', 'recipient_phone' => '0900000000', 'placed_at' => now(),
        ]);
        $coke = MenuItem::where('slug', 'coca-cola')->firstOrFail();
        OrderItem::create([
            'order_id' => $order->id, 'menu_item_id' => $coke->id, 'item_name' => $coke->name,
            'unit_price' => $coke->price, 'quantity' => 1, 'subtotal' => $coke->price, 'status' => 'PENDING',
        ]);
        $order->forceFill(['subtotal' => $coke->price, 'total_amount' => $coke->price])->save();
        $before = (int) DB::table('ingredients')->where('code', 'NL020')->value('quantity_in_stock');

        $service = app(OnlineOrderService::class);
        $service->createInvoice($order);
        $service->confirm($actor, $order->id);

        $this->assertSame('READY_NOTIFY_SHIPPER', $order->fresh()->status);
        $this->assertSame('READY', $order->items()->firstOrFail()->status);
        $this->assertSame($before - 1, (int) DB::table('ingredients')->where('code', 'NL020')->value('quantity_in_stock'));

        $service->customerCancel($actor, $order->id, 'Đổi ý');
        $service->approveCancellation($actor, $order->id);

        $this->assertSame('CANCELLED', $order->fresh()->status);
        $this->assertSame($before, (int) DB::table('ingredients')->where('code', 'NL020')->value('quantity_in_stock'));
    }
}
