<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PurchaseOrderFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_creates_and_sends_draft_without_changing_stock(): void
    {
        [$manager, , $supplierId, $ingredientId, $packagingId] = $this->fixture();
        Sanctum::actingAs($manager);

        $response = $this->postJson('/api/staff/manager/purchase-orders', [
            'supplier_id' => $supplierId,
            'requested_delivery_date' => now()->addDays(2)->toDateString(),
            'manager_note' => 'Giao buổi sáng',
            'items' => [[
                'ingredient_id' => $ingredientId,
                'ingredient_packaging_id' => $packagingId,
                'requested_purchase_quantity' => 10,
            ]],
        ])->assertCreated()->assertJsonPath('data.status', 'DRAFT');

        $orderId = $response->json('data.id');
        $this->postJson("/api/staff/manager/purchase-orders/{$orderId}/send")
            ->assertOk()
            ->assertJsonPath('data.status', 'SENT')
            ->assertJsonPath('data.sent_by', $manager->id)
            ->assertJsonPath('data.items.0.purchase_unit_price', 240_000);

        $this->assertSame(50_000, (int) DB::table('ingredients')->where('id', $ingredientId)->value('quantity_in_stock'));
        $this->assertDatabaseHas('purchase_order_items', [
            'purchase_order_id' => $orderId,
            'purchase_unit' => 'thùng',
            'conversion_quantity' => 24,
            'requested_purchase_quantity' => 10,
        ]);
    }

    public function test_manager_can_open_a_receipt_for_a_legacy_shipped_order(): void
    {
        [$manager, , , $ingredientId] = $this->fixture();
        [$orderId, $itemId] = $this->sentOrder($manager);
        DB::table('purchase_orders')->where('id', $orderId)->update([
            'status' => 'SHIPPED',
            'supplier_document_code' => 'PXK-LEGACY',
        ]);
        DB::table('purchase_order_items')->where('id', $itemId)->update([
            'supplier_accepted_quantity' => 8,
            'shipped_purchase_quantity' => 7,
        ]);

        $receipt = $this->postJson("/api/staff/manager/purchase-orders/{$orderId}/receipt")
            ->assertCreated()
            ->assertJsonPath('data.stock_import.items.0.delivered_purchase_quantity', 7)
            ->assertJsonPath('data.stock_import.items.0.quantity', 168);
        $this->assertDatabaseHas('stock_imports', [
            'id' => $receipt->json('data.stock_import.id'),
            'supplier_document_code' => 'PXK-LEGACY',
        ]);
        $this->assertSame(50_000, (int) DB::table('ingredients')->where('id', $ingredientId)->value('quantity_in_stock'));
        $this->assertDatabaseCount('inventory_transactions', 0);
    }

    public function test_manager_cannot_order_an_ingredient_from_a_different_supplier(): void
    {
        [$manager, , , $ingredientId, $packagingId] = $this->fixture();
        $otherSupplierId = DB::table('suppliers')->insertGetId([
            'code' => 'OTHER', 'name' => 'Nhà cung cấp khác', 'is_active' => true,
        ]);
        Sanctum::actingAs($manager);

        $this->postJson('/api/staff/manager/purchase-orders', [
            'supplier_id' => $otherSupplierId,
            'items' => [[
                'ingredient_id' => $ingredientId,
                'ingredient_packaging_id' => $packagingId,
                'requested_purchase_quantity' => 1,
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->assertDatabaseCount('purchase_orders', 0);
    }

    public function test_manager_cannot_send_an_order_without_a_packaging_price(): void
    {
        [$manager, , , , $packagingId] = $this->fixture();
        DB::table('ingredient_packagings')->where('id', $packagingId)->update(['supplier_price' => null]);
        [$orderId] = $this->draftOrder($manager);
        $endpoint = "/api/staff/manager/purchase-orders/{$orderId}/send";

        $this->postJson($endpoint)->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->assertDatabaseHas('purchase_orders', ['id' => $orderId, 'status' => 'DRAFT', 'sent_at' => null]);
        $this->assertDatabaseHas('purchase_order_items', ['purchase_order_id' => $orderId, 'purchase_unit_price' => null]);

        DB::table('ingredient_packagings')->where('id', $packagingId)->update(['supplier_price' => 240_000]);
        $this->postJson($endpoint)->assertOk()
            ->assertJsonPath('data.status', 'SENT')
            ->assertJsonPath('data.items.0.purchase_unit_price', 240_000);
    }

    public function test_cancelled_order_cannot_be_received(): void
    {
        [$manager, , , $ingredientId] = $this->fixture();
        [$orderId] = $this->sentOrder($manager, false);
        $endpoint = "/api/staff/manager/purchase-orders/{$orderId}";

        $this->postJson($endpoint.'/receipt')->assertUnprocessable();
        $this->postJson($endpoint.'/cancel')->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED');
        $this->postJson($endpoint.'/receive', [
            'received_at' => now('Asia/Ho_Chi_Minh')->subSecond()->format('Y-m-d H:i:s'),
        ])->assertNotFound();

        $this->assertSame(50_000, (int) DB::table('ingredients')->where('id', $ingredientId)->value('quantity_in_stock'));
        $this->assertDatabaseCount('inventory_transactions', 0);
    }

    public function test_supplier_cannot_access_manager_purchase_orders(): void
    {
        [$manager, $supplierUser, $supplierId, $ingredientId, $packagingId] = $this->fixture();
        [$orderId] = $this->sentOrder($manager);
        Sanctum::actingAs($supplierUser);

        $this->postJson('/api/staff/manager/purchase-orders', [
            'supplier_id' => $supplierId,
            'items' => [[
                'ingredient_id' => $ingredientId,
                'ingredient_packaging_id' => $packagingId,
                'requested_purchase_quantity' => 1,
            ]],
        ])->assertForbidden();
        $this->getJson("/api/staff/manager/purchase-orders/{$orderId}")->assertForbidden();
        $this->postJson("/api/staff/manager/purchase-orders/{$orderId}/confirm-handover")->assertForbidden();
        $this->postJson("/api/staff/manager/purchase-orders/{$orderId}/receipt")->assertForbidden();
    }

    public function test_decimal_purchase_quantity_is_rejected(): void
    {
        [$manager, , $supplierId, $ingredientId, $packagingId] = $this->fixture();
        Sanctum::actingAs($manager);

        $this->postJson('/api/staff/manager/purchase-orders', [
            'supplier_id' => $supplierId,
            'items' => [[
                'ingredient_id' => $ingredientId,
                'ingredient_packaging_id' => $packagingId,
                'requested_purchase_quantity' => 1.5,
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items.0.requested_purchase_quantity');
    }

    public function test_manager_receives_partially_and_confirmation_is_idempotent(): void
    {
        [$manager, , , $ingredientId] = $this->fixture();
        [$orderId, $itemId] = $this->sentOrder($manager);

        $receipt = $this->postJson("/api/staff/manager/purchase-orders/{$orderId}/receipt")
            ->assertCreated()
            ->assertJsonPath('data.stock_import.status', 'DRAFT')
            ->assertJsonPath('data.stock_import.items.0.delivered_purchase_quantity', 10);
        $stockImportId = (int) $receipt->json('data.stock_import.id');

        $this->patchJson("/api/staff/manager/purchase-orders/{$orderId}/receipt", [
            'note' => 'Đã kiểm đếm tại kho.',
            'items' => [[
                'purchase_order_item_id' => $itemId,
                'delivered_purchase_quantity' => 7,
                'accepted_purchase_quantity' => 5,
                'rejection_reason' => 'Hai thùng móp.',
                'supplier_lot_code' => 'LOT-MANAGER-01',
                'expiry_date' => now()->addMonth()->toDateString(),
            ]],
        ])->assertOk()
            ->assertJsonPath('data.stock_import.total_cost', 1_200_000)
            ->assertJsonPath('data.stock_import.items.0.rejected_purchase_quantity', 2)
            ->assertJsonPath('data.stock_import.items.0.quantity', 120);
        $this->assertSame(50_000, (int) DB::table('ingredients')->where('id', $ingredientId)->value('quantity_in_stock'));
        $this->assertDatabaseCount('inventory_transactions', 0);

        $receivedAt = now('Asia/Ho_Chi_Minh')->subSecond()->format('Y-m-d H:i:s');
        $this->postJson("/api/staff/manager/purchase-orders/{$orderId}/receive", [
            'received_at' => $receivedAt,
        ])->assertOk()
            ->assertJsonPath('data.status', 'RECEIVED')
            ->assertJsonPath('data.received_by', $manager->id)
            ->assertJsonPath('data.stock_import.status', 'CONFIRMED');

        $this->assertSame(50_120, (int) DB::table('ingredients')->where('id', $ingredientId)->value('quantity_in_stock'));
        $this->assertDatabaseHas('inventory_transactions', [
            'reference_type' => 'stock_import',
            'reference_id' => $stockImportId,
            'type' => 'IMPORT',
            'quantity' => 120,
            'stock_before' => 50_000,
            'stock_after' => 50_120,
        ]);

        $this->postJson("/api/staff/manager/purchase-orders/{$orderId}/receive", [
            'received_at' => $receivedAt,
        ])->assertOk()->assertJsonPath('data.status', 'RECEIVED');
        $this->assertSame(50_120, (int) DB::table('ingredients')->where('id', $ingredientId)->value('quantity_in_stock'));
        $this->assertDatabaseCount('inventory_transactions', 1);
    }

    public function test_receipt_rejects_invalid_counts_and_missing_rejection_reason(): void
    {
        [$manager] = $this->fixture();
        [$orderId, $itemId] = $this->sentOrder($manager);
        $this->postJson("/api/staff/manager/purchase-orders/{$orderId}/receipt")->assertCreated();

        $this->patchJson("/api/staff/manager/purchase-orders/{$orderId}/receipt", [
            'items' => [[
                'purchase_order_item_id' => $itemId,
                'delivered_purchase_quantity' => 5,
                'accepted_purchase_quantity' => 6,
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items');

        $this->patchJson("/api/staff/manager/purchase-orders/{$orderId}/receipt", [
            'items' => [[
                'purchase_order_item_id' => $itemId,
                'delivered_purchase_quantity' => 5,
                'accepted_purchase_quantity' => 4,
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items');
    }

    public function test_receipt_requires_expiry_and_splits_a_line_into_individually_returnable_lots(): void
    {
        [$manager] = $this->fixture();
        [$orderId, $lineId] = $this->sentOrder($manager);
        $url = "/api/staff/manager/purchase-orders/{$orderId}";
        $receive = ['received_at' => now('Asia/Ho_Chi_Minh')->subSecond()->format('Y-m-d H:i:s')];
        $this->postJson("$url/receipt")->assertCreated();
        $this->postJson("$url/receive", $receive)->assertUnprocessable()->assertJsonValidationErrors('expiry_date');
        $this->assertDatabaseCount('inventory_lots', 0);

        $line = ['purchase_order_item_id' => $lineId, 'delivered_purchase_quantity' => 5, 'accepted_purchase_quantity' => 5];
        $first = ['purchase_quantity' => 2, 'supplier_lot_code' => 'A', 'expiry_date' => now()->addDays(5)->toDateString()];
        $second = ['purchase_quantity' => 3, 'supplier_lot_code' => 'B', 'expiry_date' => now('Asia/Ho_Chi_Minh')->toDateString()];
        $this->patchJson("$url/receipt", ['items' => [$line + ['lots' => [$first]]]])->assertUnprocessable();
        $this->patchJson("$url/receipt", ['items' => [$line + ['lots' => [$first, $second]]]])->assertOk();
        $this->postJson("$url/receive", $receive)->assertUnprocessable()->assertJsonValidationErrors('expiry_date');
        $this->assertDatabaseCount('inventory_lots', 0);

        $second['expiry_date'] = now()->addDays(15)->toDateString();
        $this->patchJson("$url/receipt", ['items' => [$line + ['lots' => [$first, $second]]]])->assertOk();
        $items = $this->postJson("$url/receive", $receive)->assertOk()->json('data.stock_import.items');
        $this->assertCount(2, $items);
        $this->assertNotEquals($items[0]['lot_code'], $items[1]['lot_code']);
        $this->assertSame([2, 3], array_column($items, 'accepted_purchase_quantity'));
        $this->assertSame([$lineId, $lineId], array_column($items, 'purchase_order_item_id'));
        $this->postJson("$url/receive", $receive)->assertOk()->assertJsonPath('data.stock_import.items.1.lot_code', $items[1]['lot_code']);
        $this->assertDatabaseCount('inventory_lots', 2);
    }

    public function test_manager_can_reject_all_received_goods_without_changing_stock(): void
    {
        [$manager, , , $ingredientId] = $this->fixture();
        [$orderId, $itemId] = $this->sentOrder($manager);
        $this->postJson("/api/staff/manager/purchase-orders/{$orderId}/receipt")->assertCreated();
        $this->patchJson("/api/staff/manager/purchase-orders/{$orderId}/receipt", [
            'items' => [[
                'purchase_order_item_id' => $itemId,
                'delivered_purchase_quantity' => 7,
                'accepted_purchase_quantity' => 0,
                'rejection_reason' => 'Không đạt chất lượng.',
            ]],
        ])->assertOk()->assertJsonPath('data.stock_import.total_cost', 0);

        $this->postJson("/api/staff/manager/purchase-orders/{$orderId}/receive", [
            'received_at' => now('Asia/Ho_Chi_Minh')->subSecond()->format('Y-m-d H:i:s'),
        ])->assertOk()->assertJsonPath('data.status', 'RECEIVED');

        $this->assertSame(50_000, (int) DB::table('ingredients')->where('id', $ingredientId)->value('quantity_in_stock'));
        $this->assertDatabaseCount('inventory_transactions', 0);
    }

    public function test_manager_cannot_create_a_receipt_before_sending_the_order(): void
    {
        [$manager] = $this->fixture();
        [$orderId] = $this->draftOrder($manager);

        $this->postJson("/api/staff/manager/purchase-orders/{$orderId}/receipt")
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertDatabaseCount('stock_imports', 0);
    }

    public function test_stock_decreases_only_when_manager_dispatches_a_return(): void
    {
        [$manager, , , $ingredientId] = $this->fixture();
        [$orderId, $stockImportItemId] = $this->receivedOrder($manager);
        $stockBefore = (int) DB::table('ingredients')->where('id', $ingredientId)->value('quantity_in_stock');
        $response = $this->postJson("/api/staff/manager/return-requests/purchase-orders/{$orderId}", [
            'request_key' => 'a3530c1b-c9e0-40f6-9446-4ad1c2d084e1',
            'reason' => 'Bao bì rách',
            'items' => [['stock_import_item_id' => $stockImportItemId, 'quantity' => 24]],
        ])->assertCreated()->assertJsonPath('data.status', 'REQUESTED');
        $returnId = $response->json('data.id');
        $endpoint = "/api/staff/manager/return-requests/{$returnId}";

        $this->postJson($endpoint.'/receive')->assertConflict();
        $this->assertSame($stockBefore, (int) DB::table('ingredients')->where('id', $ingredientId)->value('quantity_in_stock'));

        $this->postJson($endpoint.'/dispatch')->assertOk()->assertJsonPath('data.status', 'DISPATCHED');
        $this->assertSame($stockBefore - 24, (int) DB::table('ingredients')->where('id', $ingredientId)->value('quantity_in_stock'));
        $this->postJson($endpoint.'/dispatch')->assertConflict();
        $this->postJson($endpoint.'/receive')->assertOk()->assertJsonPath('data.status', 'RECEIVED');
        $this->postJson($endpoint.'/receive')->assertConflict();
        $this->assertSame($stockBefore - 24, (int) DB::table('ingredients')->where('id', $ingredientId)->value('quantity_in_stock'));
    }

    public function test_manager_cannot_dispatch_a_legacy_rejected_return(): void
    {
        [$manager, , , $ingredientId] = $this->fixture();
        [$orderId, $stockImportItemId] = $this->receivedOrder($manager);
        $stockBefore = (int) DB::table('ingredients')->where('id', $ingredientId)->value('quantity_in_stock');
        $response = $this->postJson("/api/staff/manager/return-requests/purchase-orders/{$orderId}", [
            'request_key' => 'ac7c1093-8b8f-45cd-97e2-8bc437d8a436',
            'reason' => 'Hàng lỗi',
            'items' => [['stock_import_item_id' => $stockImportItemId, 'quantity' => 24]],
        ])->assertCreated();
        $returnId = $response->json('data.id');
        DB::table('supplier_return_requests')->where('id', $returnId)->update(['status' => 'REJECTED']);

        $this->postJson("/api/staff/manager/return-requests/{$returnId}/dispatch")->assertConflict();
        $this->assertSame($stockBefore, (int) DB::table('ingredients')->where('id', $ingredientId)->value('quantity_in_stock'));
    }

    public function test_manager_returns_received_goods_with_audited_idempotent_transaction(): void
    {
        [$manager, , , $ingredientId] = $this->fixture();
        [$orderId, $stockImportItemId] = $this->receivedOrder($manager);

        $payload = [
            'request_key' => 'c843a3fe-b99c-4b92-a8ae-f7d7f8ff4a4c',
            'reason' => 'Phát hiện bao bì rách sau khi nhập kho.',
            'items' => [[
                'stock_import_item_id' => $stockImportItemId,
                'quantity' => 24,
            ]],
        ];

        $requestResponse = $this->postJson("/api/staff/manager/return-requests/purchase-orders/{$orderId}", $payload)
            ->assertCreated()->assertJsonPath('data.status', 'REQUESTED');
        $requestId = $requestResponse->json('data.id');
        $this->postJson("/api/staff/manager/return-requests/{$requestId}/dispatch")->assertOk();
        $response = $this->getJson("/api/staff/manager/purchase-orders/{$orderId}")
            ->assertOk()
            ->assertJsonPath('data.supplier_returns.0.reason', $payload['reason'])
            ->assertJsonPath('data.supplier_returns.0.returned_by', $manager->id)
            ->assertJsonPath('data.supplier_returns.0.items.0.quantity', 24);

        $returnId = (int) $response->json('data.supplier_returns.0.id');
        $this->assertSame(50_096, (int) DB::table('ingredients')->where('id', $ingredientId)->value('quantity_in_stock'));
        $this->assertDatabaseHas('inventory_transactions', [
            'reference_type' => 'supplier_return',
            'reference_id' => $returnId,
            'type' => 'EXPORT',
            'quantity' => -24,
            'performed_by' => $manager->id,
        ]);

        $this->postJson("/api/staff/manager/return-requests/purchase-orders/{$orderId}", $payload)
            ->assertOk()
            ->assertJsonPath('data.id', $requestId);
        $this->postJson("/api/staff/manager/return-requests/purchase-orders/{$orderId}", [
            ...$payload,
            'reason' => 'Nội dung khác dùng lại cùng mã.',
        ])->assertConflict();
        $this->assertSame(50_096, (int) DB::table('ingredients')->where('id', $ingredientId)->value('quantity_in_stock'));
        $this->assertDatabaseCount('supplier_returns', 1);
        $this->assertDatabaseCount('inventory_transactions', 2);
    }

    public function test_supplier_return_cannot_exceed_current_stock_or_received_quantity(): void
    {
        [$manager, , , $ingredientId] = $this->fixture();
        [$orderId, $stockImportItemId] = $this->receivedOrder($manager);

        $this->postJson("/api/staff/manager/return-requests/purchase-orders/{$orderId}", [
            'request_key' => 'fc7ec9e3-a6a1-42e8-af87-4c41e7f4af91',
            'reason' => 'Trả hàng lỗi.',
            'items' => [['stock_import_item_id' => $stockImportItemId, 'quantity' => 121]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items');

        $requestResponse = $this->postJson("/api/staff/manager/return-requests/purchase-orders/{$orderId}", [
            'request_key' => 'fc7ec9e3-a6a1-42e8-af87-4c41e7f4af92',
            'reason' => 'Trả hàng lỗi.',
            'items' => [[
                'stock_import_item_id' => $stockImportItemId,
                'quantity' => 24,
            ]],
        ])->assertCreated();
        $lot = \App\Models\InventoryLot::where('stock_import_item_id', $stockImportItemId)->firstOrFail();
        app(\App\Services\InventoryService::class)->decreaseStock([
            'ingredient_id' => $ingredientId, 'lot_id' => $lot->id,
            'type' => 'EXPORT', 'quantity' => $lot->quantity_remaining - 10,
        ], $manager->id);
        $remainingStock = (int) DB::table('ingredients')->where('id', $ingredientId)->value('quantity_in_stock');
        $this->assertGreaterThan(24, $remainingStock);
        $this->postJson('/api/staff/manager/return-requests/'.$requestResponse->json('data.id').'/dispatch')->assertUnprocessable();

        $this->assertSame(10, $lot->fresh()->quantity_remaining);
        $this->assertSame($remainingStock, (int) DB::table('ingredients')->where('id', $ingredientId)->value('quantity_in_stock'));
        $this->assertDatabaseCount('supplier_returns', 0);
    }

    public function test_supplier_cannot_create_a_manager_return(): void
    {
        [$manager, $supplierUser] = $this->fixture();
        [$orderId, $stockImportItemId] = $this->receivedOrder($manager);
        Sanctum::actingAs($supplierUser);

        $this->postJson("/api/staff/manager/return-requests/purchase-orders/{$orderId}", [
            'request_key' => '68e89dc0-7dc5-4266-8d2c-a3547a7883bd',
            'reason' => 'Không được phép.',
            'items' => [[
                'stock_import_item_id' => $stockImportItemId,
                'quantity' => 1,
            ]],
        ])->assertForbidden();
    }

    public function test_unlinked_supplier_return_is_rejected(): void
    {
        [$manager, , , $ingredientId] = $this->fixture();
        Sanctum::actingAs($manager);

        $this->postJson('/api/staff/dashboard/inventory-transactions', [
            'ingredient_id' => $ingredientId,
            'type' => 'EXPORT',
            'quantity' => 1,
            'reason_code' => 'SUPPLIER_RETURN',
            'note' => 'Không có phiếu nhập gốc.',
            'request_key' => 'b11bc208-9dbc-4831-bbdb-f12534b50d98',
        ])->assertUnprocessable();

        $this->assertDatabaseCount('inventory_transactions', 0);
    }

    private function fixture(): array
    {
        $supplierId = DB::table('suppliers')->insertGetId([
            'code' => 'SUPPLIER_K', 'name' => 'Nhà cung cấp K', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $ingredientId = DB::table('ingredients')->insertGetId([
            'code' => 'NL001', 'name' => 'Mì', 'unit' => 'gói',
            'quantity_in_stock' => 50_000, 'min_stock_level' => 10_000,
            'import_price' => 8_000, 'supplier_id' => $supplierId, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $packagingId = DB::table('ingredient_packagings')->insertGetId([
            'ingredient_id' => $ingredientId, 'supplier_id' => $supplierId,
            'purchase_unit' => 'thùng', 'conversion_quantity' => 24,
            'supplier_price' => 240_000,
            'is_default' => true, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [
            $this->user('MANAGER', 'manager@local.test'),
            $this->user('SUPPLIER', 'supplier@local.test', $supplierId),
            $supplierId,
            $ingredientId,
            $packagingId,
        ];
    }

    private function user(string $roleCode, string $email, ?int $supplierId = null): User
    {
        $roleId = DB::table('roles')->where('code', $roleCode)->value('id');
        if (! $roleId) {
            $roleId = DB::table('roles')->insertGetId([
                'code' => $roleCode, 'name' => $roleCode,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $user = User::create([
            'name' => $roleCode,
            'email' => $email,
            'password' => 'secret123',
            'supplier_id' => $supplierId,
            'is_active' => true,
        ]);
        DB::table('user_role')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
            'assigned_at' => now(),
        ]);

        return $user;
    }

    private function draftOrder(User $manager): array
    {
        $supplierId = (int) DB::table('suppliers')->where('code', 'SUPPLIER_K')->value('id');
        $ingredientId = (int) DB::table('ingredients')->where('code', 'NL001')->value('id');
        $packagingId = (int) DB::table('ingredient_packagings')->where('ingredient_id', $ingredientId)->value('id');
        Sanctum::actingAs($manager);
        $response = $this->postJson('/api/staff/manager/purchase-orders', [
            'supplier_id' => $supplierId,
            'items' => [[
                'ingredient_id' => $ingredientId,
                'ingredient_packaging_id' => $packagingId,
                'requested_purchase_quantity' => 10,
            ]],
        ])->assertCreated();
        return [(int) $response->json('data.id'), (int) $response->json('data.items.0.id')];
    }

    private function sentOrder(User $manager, bool $confirmHandover = true): array
    {
        [$orderId, $itemId] = $this->draftOrder($manager);
        $this->postJson("/api/staff/manager/purchase-orders/{$orderId}/send")->assertOk();
        if ($confirmHandover) {
            $this->postJson("/api/staff/manager/purchase-orders/{$orderId}/confirm-handover")
                ->assertOk()->assertJsonPath('data.handover_by', $manager->id);
        }

        return [$orderId, $itemId];
    }

    private function receivedOrder(User $manager): array
    {
        [$orderId, $purchaseOrderItemId] = $this->sentOrder($manager);
        $receipt = $this->postJson("/api/staff/manager/purchase-orders/{$orderId}/receipt")->assertCreated();
        $stockImportItemId = (int) $receipt->json('data.stock_import.items.0.id');
        $this->patchJson("/api/staff/manager/purchase-orders/{$orderId}/receipt", [
            'items' => [[
                'purchase_order_item_id' => $purchaseOrderItemId,
                'delivered_purchase_quantity' => 5,
                'accepted_purchase_quantity' => 5,
                'expiry_date' => now()->addMonth()->toDateString(),
            ]],
        ])->assertOk();
        $this->postJson("/api/staff/manager/purchase-orders/{$orderId}/receive", [
            'received_at' => now('Asia/Ho_Chi_Minh')->subSecond()->format('Y-m-d H:i:s'),
        ])->assertOk();

        return [$orderId, $stockImportItemId];
    }
}
