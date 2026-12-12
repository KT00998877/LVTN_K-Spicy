<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\MenuItem;
use App\Models\User;
use App\Services\ShipperDispatchService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ShipperAssignmentVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_assignment_is_visible_without_shipper_acceptance(): void
    {
        $this->seed(DatabaseSeeder::class);
        $shipper = User::where('email', 'shipper1@kspicy.com')->firstOrFail();
        $manager = User::where('email', 'manager@kspicy.com')->firstOrFail();
        $order = Order::create([
            'code' => 'TEST-SHIPPER-1', 'order_type' => 'ONLINE', 'status' => 'PENDING',
            'payment_method' => 'COD', 'recipient_name' => 'Khách',
            'recipient_phone' => '0901234567', 'delivery_address' => 'Cần Thơ',
            'placed_at' => now(), 'delivery_latitude' => 10.03, 'delivery_longitude' => 105.77,
        ]);
        $unassigned = Order::create([
            'code' => 'TEST-SHIPPER-UNASSIGNED', 'order_type' => 'ONLINE', 'status' => 'CONFIRMED',
            'placed_at' => now(), 'delivery_latitude' => 10.03, 'delivery_longitude' => 105.77,
        ]);
        $unassigned->forceFill(['confirmed_at' => now()])->save();

        $this->actingAs($manager)->postJson("/api/staff/online-orders/{$order->id}/confirm", ['shipper_id' => $shipper->id])
            ->assertOk()->assertJsonPath('data.shipper_id', $shipper->id);
        $this->actingAs($shipper)->getJson('/api/staff/deliveries')->assertOk()
            ->assertJsonPath('data.0.id', $order->id)->assertJsonCount(1, 'data');
        $this->getJson('/api/staff/deliveries/nearby-jobs')->assertOk()->assertJsonCount(0, 'data');
        $this->assertNotNull($order->fresh()->shipper_accepted_at);
    }

    public function test_refusal_reassigns_then_notifies_manager_when_all_nearby_shippers_have_declined(): void
    {
        $this->seed(DatabaseSeeder::class);
        $first = User::where('email', 'shipper1@kspicy.com')->firstOrFail();
        $second = User::where('email', 'shipper2@kspicy.com')->firstOrFail();
        $distant = User::where('email', 'shipper3@kspicy.com')->firstOrFail();
        $manager = User::where('email', 'manager@kspicy.com')->firstOrFail();
        $dispatch = app(ShipperDispatchService::class);
        $latitude = (float) config('checkout.latitude');
        $longitude = (float) config('checkout.longitude');
        $dispatch->updateLocation($first, $latitude, $longitude);
        $dispatch->updateLocation($second, $latitude + .01, $longitude);
        $dispatch->updateLocation($distant, $latitude + .3, $longitude);
        $order = Order::create([
            'code' => 'TEST-SHIPPER-DECLINE', 'order_type' => 'ONLINE', 'status' => 'READY_NOTIFY_SHIPPER',
            'payment_method' => 'COD', 'placed_at' => now(),
        ]);
        $order->forceFill([
            'confirmed_at' => now(), 'shipper_id' => $first->id,
            'shipper_arrived_restaurant_at' => now(),
        ])->save();
        $declineUrl = "/api/staff/deliveries/{$order->id}/decline-assignment";
        $assignUrl = "/api/staff/online-orders/{$order->id}/assign-shipper";

        $this->actingAs($second)->postJson($declineUrl, ['reason' => 'Đang giao đơn khác.'])->assertNotFound();
        $this->actingAs($first)->postJson($declineUrl, ['reason' => ''])->assertUnprocessable();
        $this->postJson($declineUrl, ['reason' => 'Phương tiện gặp sự cố.'])->assertOk()->assertJsonPath('data.reassigned', true);
        $this->postJson($declineUrl, ['reason' => 'Phương tiện gặp sự cố.'])->assertNotFound();
        $this->getJson('/api/staff/deliveries')->assertOk()->assertJsonCount(0, 'data');
        $order->refresh();
        $this->assertSame($second->id, $order->shipper_id);
        $this->assertNull($order->shipper_arrived_restaurant_at);
        $this->assertNotNull($order->shipper_accepted_at);
        $this->assertSame('SHIPPER_ASSIGNED', $this->notificationFor($order, $second)['event']);
        $this->assertNull($this->notificationFor($order, $manager));

        $this->actingAs($second)->getJson('/api/staff/deliveries')->assertOk()->assertJsonPath('data.0.id', $order->id);
        $this->postJson($declineUrl, ['reason' => 'Không thể đến nhà hàng kịp.'])->assertOk()->assertJsonPath('data.reassigned', false);
        $this->assertNull($order->fresh()->shipper_id);
        $this->assertSame('READY_NOTIFY_SHIPPER', $order->fresh()->status);
        $notification = $this->notificationFor($order, $manager);
        $this->assertSame('SHIPPER_ASSIGNMENT_NEEDS_MANAGER', $notification['event']);
        $this->assertSame('/staff/manager/online-orders?order_id='.$order->id, $notification['url']);
        $this->assertStringContainsString('Không thể đến nhà hàng kịp.', $notification['message']);
        $this->assertDatabaseHas('order_events', [
            'order_id' => $order->id, 'actor_id' => $first->id,
            'event' => 'SHIPPER_ASSIGNMENT_DECLINED', 'note' => 'Phương tiện gặp sự cố.',
        ]);

        $this->postJson($assignUrl, ['shipper_id' => $distant->id])->assertForbidden();
        $this->actingAs($manager)->postJson($assignUrl, ['shipper_id' => $distant->id])
            ->assertOk()->assertJsonPath('data.shipper_id', $distant->id);
        $this->postJson($assignUrl, ['shipper_id' => $first->id])->assertConflict();
        $this->assertSame('SHIPPER_ASSIGNED', $this->notificationFor($order, $distant)['event']);
    }

    public function test_shipper_arrives_at_restaurant_before_manager_handover(): void
    {
        $this->seed(DatabaseSeeder::class);
        $shipper = User::where('email', 'shipper1@kspicy.com')->firstOrFail();
        $manager = User::where('email', 'manager@kspicy.com')->firstOrFail();
        $menu = MenuItem::where('slug', 'mi-cay-bo-nho')->firstOrFail();
        $order = Order::create([
            'code' => 'TEST-SHIPPER-ARRIVAL', 'order_type' => 'ONLINE',
            'status' => 'READY_NOTIFY_SHIPPER', 'placed_at' => now(),
        ]);
        $order->forceFill(['shipper_id' => $shipper->id, 'confirmed_at' => now()])->save();
        OrderItem::create([
            'order_id' => $order->id, 'menu_item_id' => $menu->id, 'item_name' => $menu->name,
            'unit_price' => $menu->price, 'quantity' => 1, 'subtotal' => $menu->price, 'status' => 'READY',
        ]);

        $this->actingAs($manager)->postJson("/api/staff/online-orders/{$order->id}/handover", ['shipper_id' => $shipper->id])
            ->assertStatus(409);
        $this->actingAs($shipper)->postJson("/api/staff/deliveries/{$order->id}/arrived-restaurant")
            ->assertOk()->assertJsonPath('data.shipper_arrived_restaurant_at', fn ($value) => $value !== null);
        $arrivedAt = $order->fresh()->shipper_arrived_restaurant_at;
        $this->actingAs($shipper)->postJson("/api/staff/deliveries/{$order->id}/arrived-restaurant")->assertOk();
        $this->assertEquals($arrivedAt, $order->fresh()->shipper_arrived_restaurant_at);
        $this->actingAs($manager)->postJson("/api/staff/online-orders/{$order->id}/handover", ['shipper_id' => $shipper->id])
            ->assertOk();
        $this->assertSame('DELIVERING', $order->fresh()->status);
        $this->actingAs($shipper)->postJson("/api/staff/deliveries/{$order->id}/decline-assignment", ['reason' => 'Lý do khác'])
            ->assertConflict();
    }

    private function notificationFor(Order $order, User $user): ?array
    {
        $data = DB::table('notifications')->where('notifiable_id', $user->id)
            ->where('data->order_id', $order->id)->value('data');

        return $data === null ? null : json_decode($data, true, flags: JSON_THROW_ON_ERROR);
    }
}
