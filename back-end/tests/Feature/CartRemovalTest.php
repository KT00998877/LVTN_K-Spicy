<?php

namespace Tests\Feature;

use App\Models\MenuItem;
use App\Models\User;
use App\Services\CartService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CartRemovalTest extends TestCase
{
    use RefreshDatabase;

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

        $fullQuote = $this->actingAs($user)->postJson('/api/checkout/quote', ['order_type' => 'TAKEAWAY'])->assertOk()->json('total');
        $selectedQuote = $this->postJson('/api/checkout/quote', [
            'order_type' => 'TAKEAWAY', 'selected_item_ids' => [$items[0]->id],
        ])->assertOk()->json('total');
        $this->assertLessThan($fullQuote, $selectedQuote);

        $this->actingAs($user)->postJson('/api/cart/checkout', [
            'order_type' => 'TAKEAWAY', 'payment_method' => 'COD',
            'recipient_name' => 'Khách', 'recipient_phone' => '0912345678',
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
            'cart_version' => $version, 'selected_item_ids' => [$items[0]->id],
        ])->assertCreated();

        $this->assertDatabaseMissing('cart_items', ['id' => $items[0]->id]);
        $this->assertDatabaseHas('cart_items', ['id' => $items[1]->id]);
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
}
