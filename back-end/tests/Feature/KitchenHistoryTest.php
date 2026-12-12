<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Ingredient;
use App\Models\InventoryTransaction;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class KitchenHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $kitchen;
    private MenuItem $dish;
    private Order $order;
    private const URL = '/api/staff/kitchen/history?from=2026-12-12&to=2026-12-12';

    protected function setUp(): void
    {
        parent::setUp();
        $this->kitchen = User::factory()->create(['is_active' => true]);
        $roleId = DB::table('roles')->insertGetId(['code' => 'KITCHEN', 'name' => 'Bếp']);
        $this->kitchen->roles()->attach($roleId);
        $category = Category::create(['name' => 'Mì cay', 'slug' => 'mi-cay-han-quoc']);
        $this->dish = MenuItem::create([
            'category_id' => $category->id, 'name' => 'Mì cay bò', 'slug' => 'mi-cay-bo', 'price' => 50000,
        ]);
        $this->order = Order::create(['code' => 'HISTORY-01', 'order_type' => 'DINE_IN', 'status' => 'COMPLETED']);
    }

    public function test_filters_by_vietnamese_cooking_date_including_directly_ready_and_closed_orders(): void
    {
        $this->item(['started_at' => '2026-12-11 16:59:59']);
        $first = $this->item(['started_at' => '2026-12-11 17:00:00', 'quantity' => 2]);
        $last = $this->item(['started_at' => '2026-12-12 16:59:59']);
        $this->item(['started_at' => '2026-12-12 17:00:00']);
        $direct = $this->item(['started_at' => null, 'ready_at' => '2026-12-12 04:00:00']);
        $this->item(['started_at' => null, 'ready_at' => null, 'status' => 'PENDING']);
        $category = Category::create(['name' => 'Đồ uống', 'slug' => 'do-uong']);
        $drink = MenuItem::create(['category_id' => $category->id, 'name' => 'Coca', 'slug' => 'coca', 'price' => 10000]);
        $this->item(['menu_item_id' => $drink->id]);

        $response = $this->actingAs($this->kitchen)->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.history.total', 3)
            ->assertJsonPath('data.summary.total_quantity', 4)
            ->assertJsonPath('data.summary.completed_quantity', 4)
            ->assertJsonPath('data.summary.total_orders', 1);
        $this->assertSame([$last->id, $direct->id, $first->id], array_column($response->json('data.history.data'), 'id'));
    }

    public function test_sums_actual_consumption_and_subtracts_restores_even_after_selected_period(): void
    {
        $item = $this->item(['quantity' => 2]);
        $oldItem = $this->item(['started_at' => '2026-12-10 04:00:00']);
        $beef = Ingredient::create(['code' => 'NL-BEEF', 'name' => 'Bò', 'unit' => 'g']);
        $egg = Ingredient::create(['code' => 'NL-EGG', 'name' => 'Trứng', 'unit' => 'quả']);
        $returned = Ingredient::create(['code' => 'NL-RETURN', 'name' => 'Đã hoàn hết', 'unit' => 'g']);
        $this->transaction($item, $beef, -250);
        $this->transaction($item, $beef, 50, ['type' => 'ADJUSTMENT', 'reference_type' => 'order_item_restore', 'transacted_at' => '2026-12-13 04:00:00']);
        $this->transaction($item, $egg, -2);
        $this->transaction($item, $returned, -10);
        $this->transaction($item, $returned, 10, ['type' => 'ADJUSTMENT', 'reference_type' => 'order_item_restore']);
        $this->transaction($item, $beef, -900, ['reference_type' => 'stock_export']);
        $this->transaction($item, $beef, 999, ['type' => 'IMPORT']);
        $this->transaction($oldItem, $beef, -800);
        // Changing a recipe must not change historical consumption.
        $this->dish->recipes()->create(['ingredient_id' => $beef->id, 'quantity_required' => 999, 'waste_factor' => 1]);

        $response = $this->actingAs($this->kitchen)->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.summary.ingredient_count', 2);
        $used = collect($response->json('data.ingredients'))->keyBy('code');
        $this->assertEquals(200, $used['NL-BEEF']['used_quantity']);
        $this->assertSame('g', $used['NL-BEEF']['unit']);
        $this->assertEquals(2, $used['NL-EGG']['used_quantity']);
        $this->assertSame('quả', $used['NL-EGG']['unit']);
    }

    public function test_pagination_keeps_summary_and_ingredient_totals_for_entire_period(): void
    {
        $ingredient = Ingredient::create(['code' => 'NL01', 'name' => 'Mì', 'unit' => 'gói']);
        for ($index = 0; $index < 21; $index++) {
            $item = $this->item(['quantity' => 2, 'status' => $index === 0 ? 'PREPARING' : 'READY']);
            $this->transaction($item, $ingredient, -2);
        }
        $this->actingAs($this->kitchen)->getJson(self::URL.'&page=2')->assertOk()
            ->assertJsonCount(1, 'data.history.data')
            ->assertJsonPath('data.history.current_page', 2)
            ->assertJsonPath('data.history.last_page', 2)
            ->assertJsonPath('data.history.total', 21)
            ->assertJsonPath('data.summary.total_quantity', 42)
            ->assertJsonPath('data.summary.completed_quantity', 40)
            ->assertJsonPath('data.summary.preparing_quantity', 2)
            ->assertJsonPath('data.ingredients.0.used_quantity', 42);
    }

    public function test_empty_period_returns_zero_totals(): void
    {
        $this->actingAs($this->kitchen)->getJson(self::URL)->assertOk()
            ->assertJsonCount(0, 'data.history.data')
            ->assertJsonCount(0, 'data.ingredients')
            ->assertJsonPath('data.summary.total_quantity', 0)
            ->assertJsonPath('data.summary.ingredient_count', 0);
    }

    public function test_rejects_invalid_dates_and_reversed_periods(): void
    {
        $this->actingAs($this->kitchen)->getJson('/api/staff/kitchen/history?from=2026-12-13&to=2026-12-12')
            ->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson('/api/staff/kitchen/history?from=invalid&to=2026-12-12')
            ->assertUnprocessable()->assertJsonValidationErrors('from');
        $this->getJson('/api/staff/kitchen/history')->assertUnprocessable()->assertJsonValidationErrors(['from', 'to']);
    }

    public function test_history_requires_kitchen_or_manager_role(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['is_active' => true]))->getJson(self::URL)->assertForbidden();
        $manager = User::factory()->create(['is_active' => true]);
        $roleId = DB::table('roles')->insertGetId(['code' => 'MANAGER', 'name' => 'Quản lý']);
        $manager->roles()->attach($roleId);
        $this->actingAs($manager)->getJson(self::URL)->assertOk();
    }

    private function item(array $attributes = []): OrderItem
    {
        return OrderItem::create(array_merge([
            'order_id' => $this->order->id, 'menu_item_id' => $this->dish->id,
            'item_name' => $this->dish->name, 'unit_price' => 50000, 'quantity' => 1, 'subtotal' => 50000,
            'status' => 'READY', 'started_at' => '2026-12-12 04:00:00', 'ready_at' => '2026-12-12 04:10:00',
        ], $attributes));
    }

    private function transaction(OrderItem $item, Ingredient $ingredient, int $quantity, array $attributes = []): void
    {
        InventoryTransaction::create(array_merge([
            'ingredient_id' => $ingredient->id, 'quantity' => $quantity, 'type' => 'EXPORT',
            'reference_type' => 'order_item', 'reference_id' => $item->id, 'transacted_at' => '2026-12-12 04:00:00',
        ], $attributes));
    }
}
