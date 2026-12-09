<?php

namespace Tests\Feature;

use App\Models\InventoryLot;
use App\Models\{MenuItem, MenuItemSuggestion, Order, OrderItem, User};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\VerifiedInventory;
use Tests\TestCase;

class CartStockTest extends TestCase
{
    use RefreshDatabase, VerifiedInventory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Http::fake(['router.project-osrm.org/*' => Http::response([
            'code' => 'Ok', 'routes' => [['distance' => 500, 'duration' => 120]],
        ])]);
    }

    public function test_mandu_stays_on_the_menu_when_sold_out_and_reopens_with_enough_stock(): void
    {
        $mandu = $this->menu('mandu-banh-xep-chien');
        $this->assertFalse($mandu->auto_availability_enabled);
        $this->setStock('NL042', 0);
        $this->getJson('/api/menu?category=mon-phu&search=Mandu')->assertOk()
            ->assertJsonPath('data.0.slug', $mandu->slug)
            ->assertJsonPath('data.0.is_available', false);

        $this->actingAs(User::factory()->create())->postJson('/api/cart', $this->line($mandu, 1))
            ->assertUnprocessable()
            ->assertJsonPath('errors.cart.0', 'Số lượng đã chọn vượt quá số phần còn lại. Vui lòng giảm số lượng hoặc chọn món khác.');
        $this->assertDatabaseCount('cart_items', 0);

        $this->setStock('NL042', 2);
        $this->getJson("/api/menu/{$mandu->slug}")->assertOk()->assertJsonPath('data.is_available', false);
        $this->setStock('NL042', 3);
        $this->getJson("/api/menu/{$mandu->slug}")->assertOk()->assertJsonPath('data.is_available', true);
        $this->postJson('/api/cart', $this->line($mandu, 1))->assertCreated();

        $this->setStock('NL042', 0);
        $this->checkout()->assertUnprocessable()->assertJsonValidationErrors('cart');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_cart_cannot_add_or_increase_past_shared_noodle_stock_but_can_reduce(): void
    {
        $this->setStock('NL001', 100);
        $small = $this->menu('mi-cay-bo-nho');
        $large = $this->menu('mi-cay-bo-lon');
        $this->actingAs(User::factory()->create());

        $line = $this->postJson('/api/cart', $this->line($small, 60))->assertCreated()->json('data.id');
        $this->postJson('/api/cart', $this->line($large, 20))->assertCreated();
        $version = $this->getJson('/api/cart')->assertOk()->json('data.version');

        $this->postJson('/api/cart', $this->line($small, 1))->assertUnprocessable()
            ->assertJsonValidationErrors('cart');
        $this->putJson("/api/cart/items/{$line}", ['quantity' => 61])->assertUnprocessable()->assertJsonValidationErrors('cart');
        $this->getJson('/api/cart')->assertOk()->assertJsonCount(2, 'data.items')->assertJsonPath('data.version', $version);
        $this->assertDatabaseHas('cart_items', ['id' => $line, 'quantity' => 60]);

        $this->setStock('NL001', 98);
        $this->putJson("/api/cart/items/{$line}", ['quantity' => 59])->assertOk();
        $this->postJson('/api/checkout/quote', $this->deliveryQuote())->assertUnprocessable()
            ->assertJsonValidationErrors('cart');
        $this->postJson('/api/checkout/quote', [...$this->deliveryQuote(), 'selected_item_ids' => [$line]])->assertOk();
    }

    public function test_sting_stock_is_reserved_at_checkout_not_when_added_to_cart(): void
    {
        $this->setStock('NL044', 3);
        $sting = $this->menu('sting');
        $first = User::factory()->create();
        $second = User::factory()->create();

        $this->actingAs($second)->postJson('/api/cart', $this->line($sting, 4))->assertUnprocessable()
            ->assertJsonValidationErrors('cart');
        $line = $this->postJson('/api/cart', $this->line($sting, 3))->assertCreated()->json('data.id');
        $this->actingAs($first)->postJson('/api/cart', $this->line($sting, 2))->assertCreated();
        $this->checkout()->assertCreated();
        $this->assertDatabaseHas('ingredients', ['code' => 'NL044', 'quantity_in_stock' => 3]);

        $this->actingAs($second);
        $this->checkout()->assertUnprocessable()
            ->assertJsonValidationErrors('cart');
        $this->assertDatabaseCount('checkout_requests', 1);
        $this->assertDatabaseHas('cart_items', ['id' => $line, 'quantity' => 3]);
        $this->putJson("/api/cart/items/{$line}", ['quantity' => 1])->assertOk();
        $this->checkout()->assertCreated();
    }

    public function test_topping_quantity_and_combo_drink_are_checked_before_committing_the_cart(): void
    {
        $this->setStock('NL005', 9);
        $this->setStock('NL044', 1);
        $small = $this->menu('mi-cay-bo-nho');
        $topping = $this->menu('them-cha-ca');
        $sting = $this->menu('sting');
        $combo = MenuItemSuggestion::create([
            'menu_item_id' => $small->id, 'suggested_item_id' => $sting->id, 'combo_price' => $small->price,
        ]);
        $this->actingAs(User::factory()->create());

        $this->postJson('/api/cart', $this->line($small, 2) + ['topping_ids' => [$topping->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('cart');
        $this->postJson('/api/cart/combo', ['suggestion_id' => $combo->id, 'main' => $this->line($small, 2)])
            ->assertUnprocessable()->assertJsonValidationErrors('cart');
        $this->assertDatabaseCount('cart_items', 0);
        $this->postJson('/api/cart/combo', ['suggestion_id' => $combo->id, 'main' => $this->line($small, 1)])->assertCreated();
        $this->assertDatabaseCount('cart_items', 2);
    }

    public function test_reorder_skips_the_short_item_and_adds_the_others(): void
    {
        $this->setStock('NL001', 0);
        $this->setStock('NL044', 1);
        $small = $this->menu('mi-cay-bo-nho');
        $sting = $this->menu('sting');
        $customer = User::factory()->create();
        $order = Order::create([
            'code' => 'PAST-ORDER', 'customer_id' => $customer->id, 'order_type' => 'TAKEAWAY',
            'status' => 'COMPLETED', 'placed_at' => now(),
        ]);
        foreach ([$small, $sting] as $menu) {
            OrderItem::create([
                'order_id' => $order->id, 'menu_item_id' => $menu->id, 'item_name' => $menu->name,
                'unit_price' => $menu->price, 'subtotal' => $menu->price, 'quantity' => 1, 'status' => 'SERVED',
            ]);
        }

        $this->actingAs($customer)->postJson("/api/orders/me/{$order->id}/reorder")->assertOk()
            ->assertJsonPath('data.added.0', $sting->name)
            ->assertJsonPath('data.skipped.0.name', $small->name)
            ->assertJsonPath('data.skipped.0.reason', 'Số lượng đã chọn vượt quá số phần còn lại. Vui lòng giảm số lượng hoặc chọn món khác.');
        $this->assertDatabaseCount('cart_items', 1);
    }

    private function setStock(string $ingredient, int $quantity): void
    {
        $stock = \App\Models\Ingredient::where('code', $ingredient)->firstOrFail();
        $stock->update(['quantity_in_stock' => $quantity]);
        $existing = InventoryLot::where('ingredient_id', $stock->id)->first();
        if ($existing) {
            $existing->update(['quantity_remaining' => $quantity]);
        } elseif ($quantity > 0) {
            $this->verifyStock($stock);
        }
    }

    private function menu(string $slug): MenuItem
    {
        return MenuItem::where('slug', $slug)->firstOrFail();
    }

    private function line(MenuItem $item, int $quantity): array
    {
        return ['menu_item_id' => $item->id, 'quantity' => $quantity, 'spicy_level' => 0];
    }

    private function checkout(): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/cart/checkout', [
            ...$this->deliveryQuote(), 'delivery_address' => 'Địa chỉ giao hàng của khách', 'payment_method' => 'COD',
            'recipient_name' => 'Khách', 'recipient_phone' => '0912345678',
            'cart_version' => $this->getJson('/api/cart')->assertOk()->json('data.version'),
            'idempotency_key' => (string) Str::uuid(),
        ]);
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
