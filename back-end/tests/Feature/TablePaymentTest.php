<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TablePaymentTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('unservedStates')]
    public function test_table_payment_rejects_unserved_items_without_recording_money_or_releasing_table(string $orderStatus, string $itemStatus): void
    {
        [$waiter, $orderId, $sessionId, $tableId, $menuId] = $this->tableOrder($orderStatus, $itemStatus);
        $this->actingAs($waiter);
        DB::table('order_items')->insert([
            'order_id' => $orderId, 'menu_item_id' => $menuId, 'item_name' => 'Món đã bưng',
            'unit_price' => 50000, 'quantity' => 1, 'subtotal' => 50000, 'status' => 'SERVED',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('orders')->where('id', $orderId)->update(['subtotal' => 100000, 'total_amount' => 100000]);
        foreach (['CASH', 'TRANSFER', 'QR'] as $method) {
            $this->postJson("/api/staff/orders/{$orderId}/collect-payment", [
                'method' => $method, 'expected_amount' => 100000, 'confirmed_received' => true,
                'transaction_ref' => $method === 'CASH' ? null : 'BANK-UNSERVED',
            ])->assertUnprocessable()->assertJsonValidationErrors('order');
        }
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'status' => $orderStatus, 'completed_at' => null]);
        $this->assertDatabaseHas('table_sessions', ['id' => $sessionId, 'status' => 'OPEN']);
        $this->assertDatabaseHas('tables', ['id' => $tableId, 'status' => 'OCCUPIED']);
    }

    public static function unservedStates(): array
    {
        return [
            'waiting for kitchen' => ['PENDING', 'PENDING'],
            'cooking' => ['PREPARING', 'PREPARING'],
            'ready but not served' => ['READY', 'READY'],
            'stale parent with ready item' => ['SERVED', 'READY'],
            'stale parent with cooking item' => ['SERVED', 'PREPARING'],
            'stale parent with pending item' => ['SERVED', 'PENDING'],
        ];
    }

    public function test_payment_succeeds_after_waiter_confirms_serving_and_ignores_cancelled_items(): void
    {
        [$waiter, $orderId, $sessionId, $tableId, $menuId] = $this->tableOrder('READY', 'READY');
        DB::table('order_items')->insert([
            'order_id' => $orderId, 'menu_item_id' => $menuId, 'item_name' => 'Món đã hủy',
            'unit_price' => 50000, 'quantity' => 1, 'subtotal' => 50000, 'status' => 'CANCELLED',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $itemId = DB::table('order_items')->where('order_id', $orderId)->where('status', 'READY')->value('id');
        $this->actingAs($waiter)->patchJson("/api/staff/orders/{$orderId}/items/{$itemId}/status", ['status' => 'SERVED'])
            ->assertOk()->assertJsonPath('data.status', 'SERVED');
        $this->postJson("/api/staff/orders/{$orderId}/collect-payment", [
            'method' => 'CASH', 'expected_amount' => 50000, 'confirmed_received' => true,
        ])->assertOk()->assertJsonPath('data.status', 'COMPLETED');
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('table_sessions', ['id' => $sessionId, 'status' => 'CLOSED']);
        $this->assertDatabaseHas('tables', ['id' => $tableId, 'status' => 'AVAILABLE']);
    }

    public function test_cashier_cannot_collect_table_invoice_until_all_items_are_served(): void
    {
        [, $orderId, $sessionId, $tableId] = $this->tableOrder('SERVED', 'READY');
        $cashier = User::factory()->create(['is_active' => true]);
        $cashier->roles()->attach(DB::table('roles')->where('code', 'CASHIER')->value('id'));
        $invoiceId = DB::table('invoices')->insertGetId([
            'order_id' => $orderId, 'code' => 'HD-UNSERVED', 'subtotal' => 50000, 'total_amount' => 50000,
            'paid_amount' => 0, 'status' => 'UNPAID', 'issued_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($cashier)->patchJson("/api/staff/invoices/{$invoiceId}/pay", ['method' => 'CASH', 'amount' => 50000])
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->getJson("/api/staff/invoices/{$invoiceId}")->assertOk()
            ->assertJsonPath('data.payment_block_reason', 'Cần xác nhận đã bưng tất cả món trước khi thu tiền.');
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('invoices', ['id' => $invoiceId, 'status' => 'UNPAID', 'paid_amount' => 0]);
        $this->assertDatabaseHas('table_sessions', ['id' => $sessionId, 'status' => 'OPEN']);
        $this->assertDatabaseHas('tables', ['id' => $tableId, 'status' => 'OCCUPIED']);

        DB::table('order_items')->where('order_id', $orderId)->update(['status' => 'SERVED', 'served_at' => now()]);
        $this->patchJson("/api/staff/invoices/{$invoiceId}/pay", ['method' => 'CASH', 'amount' => 50000])->assertOk();
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_table_payment_requires_received_money_and_cannot_be_recorded_twice(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $waiter = User::factory()->create(['is_active' => true]);
        $waiter->roles()->attach(DB::table('roles')->where('code', 'WAITER')->value('id'));
        $this->actingAs($waiter);
        $tableId = DB::table('tables')->insertGetId(['code' => 'B01', 'status' => 'OCCUPIED', 'created_at' => now(), 'updated_at' => now()]);
        $sessionId = DB::table('table_sessions')->insertGetId(['table_id' => $tableId, 'waiter_id' => $waiter->id, 'status' => 'OPEN', 'created_at' => now(), 'updated_at' => now()]);
        $orderId = DB::table('orders')->insertGetId(['code' => 'ORD-TEST-001', 'table_session_id' => $sessionId, 'waiter_id' => $waiter->id, 'order_type' => 'DINE_IN', 'status' => 'SERVED', 'subtotal' => 50000, 'total_amount' => 50000, 'created_at' => now(), 'updated_at' => now()]);
        $categoryId = DB::table('categories')->insertGetId(['name' => 'Mì cay', 'slug' => 'mi-cay', 'created_at' => now(), 'updated_at' => now()]);
        $menuId = DB::table('menu_items')->insertGetId(['category_id' => $categoryId, 'name' => 'Mì cay', 'slug' => 'mi-cay-test', 'price' => 50000, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('order_items')->insert(['order_id' => $orderId, 'menu_item_id' => $menuId, 'item_name' => 'Mì cay', 'unit_price' => 50000, 'quantity' => 1, 'subtotal' => 50000, 'status' => 'SERVED', 'created_at' => now(), 'updated_at' => now()]);

        $url = "/api/staff/orders/{$orderId}/collect-payment";
        $this->postJson($url, ['method' => 'CASH', 'expected_amount' => 50000])->assertUnprocessable();
        $this->postJson($url, ['method' => 'TRANSFER', 'expected_amount' => 50000, 'confirmed_received' => true])->assertUnprocessable();
        $this->postJson($url, ['method' => 'CASH', 'expected_amount' => 40000, 'confirmed_received' => true])->assertUnprocessable();
        $this->assertDatabaseCount('payments', 0);

        $this->postJson($url, ['method' => 'TRANSFER', 'expected_amount' => 50000, 'transaction_ref' => 'BANK-001', 'confirmed_received' => true])->assertOk();
        $this->assertDatabaseHas('payments', ['method' => 'BANK_TRANSFER', 'amount' => 50000, 'transaction_ref' => 'BANK-001', 'status' => 'SUCCESS', 'processed_by' => $waiter->id]);
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'status' => 'COMPLETED', 'invoice_requested_at' => null]);
        $this->assertDatabaseHas('table_sessions', ['id' => $sessionId, 'status' => 'CLOSED']);
        $this->assertDatabaseHas('tables', ['id' => $tableId, 'status' => 'AVAILABLE']);

        $this->postJson($url, ['method' => 'CASH', 'expected_amount' => 50000, 'confirmed_received' => true])->assertUnprocessable();
        $this->assertDatabaseCount('payments', 1);

        $invoiceUrl = "/api/staff/orders/{$orderId}/request-invoice";
        $requestedAt = $this->postJson($invoiceUrl)->assertOk()->json('data.invoice_requested_at');
        $this->assertIsString($requestedAt);
        $this->travel(1)->minutes();
        $this->postJson($invoiceUrl)->assertOk()->assertJsonPath('data.invoice_requested_at', $requestedAt);

        $cashier = User::factory()->create(['is_active' => true]);
        $cashier->roles()->attach(DB::table('roles')->where('code', 'CASHIER')->value('id'));
        $this->actingAs($cashier)->getJson('/api/staff/orders?status=COMPLETED')->assertOk()
            ->assertJsonPath('data.0.id', $orderId)
            ->assertJsonPath('data.0.invoice_requested_at', $requestedAt)
            ->assertJsonPath('data.0.invoice_exported_at', null);
        $this->postJson("/api/staff/invoices/export-order/{$orderId}")->assertOk()->assertJsonPath('data.order_id', $orderId);
        $this->assertNotNull(DB::table('orders')->where('id', $orderId)->value('invoice_exported_at'));
        $this->assertDatabaseCount('payments', 1);
    }

    private function tableOrder(string $orderStatus, string $itemStatus): array
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $waiter = User::factory()->create(['is_active' => true]);
        $waiter->roles()->attach(DB::table('roles')->where('code', 'WAITER')->value('id'));
        $tableId = DB::table('tables')->insertGetId(['code' => 'B01', 'status' => 'OCCUPIED', 'created_at' => now(), 'updated_at' => now()]);
        $sessionId = DB::table('table_sessions')->insertGetId(['table_id' => $tableId, 'waiter_id' => $waiter->id, 'status' => 'OPEN', 'created_at' => now(), 'updated_at' => now()]);
        $orderId = DB::table('orders')->insertGetId(['code' => 'ORD-SERVE-FIRST', 'table_session_id' => $sessionId, 'waiter_id' => $waiter->id, 'order_type' => 'DINE_IN', 'status' => $orderStatus, 'subtotal' => 50000, 'total_amount' => 50000, 'created_at' => now(), 'updated_at' => now()]);
        $categoryId = DB::table('categories')->insertGetId(['name' => 'Mì cay', 'slug' => 'mi-cay-han-quoc', 'created_at' => now(), 'updated_at' => now()]);
        $menuId = DB::table('menu_items')->insertGetId(['category_id' => $categoryId, 'name' => 'Mì cay', 'slug' => 'mi-cay-test', 'price' => 50000, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('order_items')->insert(['order_id' => $orderId, 'menu_item_id' => $menuId, 'item_name' => 'Mì cay', 'unit_price' => 50000, 'quantity' => 1, 'subtotal' => 50000, 'status' => $itemStatus, 'created_at' => now(), 'updated_at' => now()]);
        return [$waiter, $orderId, $sessionId, $tableId, $menuId];
    }
}
