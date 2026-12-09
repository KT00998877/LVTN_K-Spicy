<?php

namespace Tests\Feature;

use App\Models\MenuItem;
use App\Models\Order;
use App\Models\User;
use App\Services\CartService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class CartRemovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['router.project-osrm.org/*' => Http::response([
            'code' => 'Ok', 'routes' => [['distance' => 500, 'duration' => 120]],
        ])]);
    }

    public function test_stale_flash_sale_quote_does_not_create_an_order_or_empty_cart(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->freezeTime();
        $user = User::firstOrFail();
        $menu = MenuItem::where('slug', 'coca-cola')->firstOrFail();
        $menu->update(['flash_sale_discount' => 5000, 'flash_sale_starts_at' => now(), 'flash_sale_ends_at' => now()->addMinute()]);
        $item = app(CartService::class)->addItem($user, [
            'menu_item_id' => $menu->id, 'quantity' => 1, 'spicy_level' => 0, 'topping_ids' => [],
        ]);
        $version = DB::table('carts')->where('user_id', $user->id)->value('version');
        $quote = $this->actingAs($user)->postJson('/api/checkout/quote', $this->deliveryQuote())
            ->assertOk()->json('total');
        $this->assertEquals($menu->price - 5000 + config('checkout.base_fee'), $quote);

        $this->travel(1)->minute();
        $payload = [
            ...$this->deliveryQuote(), 'delivery_address' => 'Địa chỉ giao hàng của khách', 'payment_method' => 'COD', 'cart_version' => $version,
            'recipient_name' => 'Khách', 'recipient_phone' => '0912345678', 'quoted_total' => $quote,
            'selected_item_ids' => [$item->id], 'idempotency_key' => (string) Str::uuid(),
        ];
        $this->postJson('/api/cart/checkout', $payload)->assertConflict();
        $this->assertDatabaseHas('cart_items', ['id' => $item->id]);
        $this->assertDatabaseMissing('checkout_requests', ['idempotency_key' => $payload['idempotency_key']]);
        $payload['quoted_total'] = $this->postJson('/api/checkout/quote', $this->deliveryQuote())->assertOk()->json('total');
        $this->postJson('/api/cart/checkout', $payload)->assertCreated();
    }

    public function test_checkout_only_selected_items_and_keeps_the_rest_in_cart(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::firstOrFail();
        $menus = MenuItem::where('is_active', true)->where('is_available', true)->limit(2)->get();
        $this->assertCount(2, $menus);
        $service = app(CartService::class);
        $items = $menus->map(fn (MenuItem $menu) => $service->addItem($user, [
            'menu_item_id' => $menu->id, 'quantity' => 1, 'spicy_level' => 0,
            'note' => '', 'topping_ids' => [],
        ]));
        $version = (int) DB::table('carts')->where('user_id', $user->id)->value('version');

        $fullQuote = $this->actingAs($user)->postJson('/api/checkout/quote', $this->deliveryQuote())->assertOk()->json('total');
        $selectedQuote = $this->postJson('/api/checkout/quote', [
            ...$this->deliveryQuote(), 'selected_item_ids' => [$items[0]->id],
        ])->assertOk()->json('total');
        $this->assertLessThan($fullQuote, $selectedQuote);

        $this->actingAs($user)->postJson('/api/cart/checkout', [
            ...$this->deliveryQuote(), 'delivery_address' => 'Địa chỉ giao hàng của khách', 'payment_method' => 'COD',
            'recipient_name' => 'Khách', 'recipient_phone' => '0912345678',
            'idempotency_key' => (string) Str::uuid(),
            'cart_version' => $version, 'selected_item_ids' => [$items[0]->id],
        ])->assertCreated();

        $this->assertDatabaseMissing('cart_items', ['id' => $items[0]->id]);
        $this->assertDatabaseHas('cart_items', ['id' => $items[1]->id]);
    }

    public function test_takeaway_checkout_cannot_price_or_create_a_new_order_but_can_recover_an_existing_one(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->postJson('/api/checkout/quote', ['order_type' => 'TAKEAWAY'])
            ->assertUnprocessable()->assertJsonValidationErrors('order_type');

        $key = (string) Str::uuid();
        $recipient = ['recipient_name' => 'Khách', 'recipient_phone' => '0912345678'];
        $payload = [
            'order_type' => 'TAKEAWAY', 'payment_method' => 'COD',
            'idempotency_key' => $key, 'cart_version' => 1,
            ...$recipient,
        ];
        $this->postJson('/api/cart/checkout', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('order_type');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('checkout_requests', 0);

        $order = Order::create([
            'code' => 'LEGACY-TAKEAWAY', 'customer_id' => $user->id,
            'order_type' => 'TAKEAWAY', 'status' => 'PENDING', 'placed_at' => now(),
        ]);
        DB::table('checkout_requests')->insert([
            'user_id' => $user->id, 'idempotency_key' => $key, 'order_id' => $order->id,
            'request_hash' => hash('sha256', json_encode(['TAKEAWAY', 'COD', null, 1, $recipient, null], JSON_THROW_ON_ERROR)),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->postJson('/api/cart/checkout', $payload)->assertCreated()
            ->assertJsonPath('data.order_id', $order->id);
        $this->postJson('/api/cart/checkout', [...$payload, 'recipient_name' => 'Tên khác'])->assertConflict();
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_delete_returns_the_updated_cart_without_a_second_read(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::firstOrFail();
        $menu = MenuItem::where('slug', 'coca-cola')->firstOrFail();
        $item = app(CartService::class)->addItem($user, [
            'menu_item_id' => $menu->id, 'quantity' => 1, 'spicy_level' => 0,
            'note' => '', 'topping_ids' => [],
        ]);
        $version = (int) DB::table('carts')->where('user_id', $user->id)->value('version');

        $this->actingAs($user)->deleteJson("/api/cart/items/{$item->id}")
            ->assertOk()
            ->assertJsonCount(0, 'data.items')
            ->assertJsonPath('data.total_quantity', 0)
            ->assertJsonPath('data.version', $version + 1);
    }

    private function deliveryQuote(): array
    {
        return [
            'order_type' => 'ONLINE',
            'delivery_latitude' => config('checkout.latitude'),
            'delivery_longitude' => config('checkout.longitude'),
        ];
    }
}
