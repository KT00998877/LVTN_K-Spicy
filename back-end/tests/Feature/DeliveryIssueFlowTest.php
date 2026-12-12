<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Services\OnlineOrderService;
use App\Services\CartService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DeliveryIssueFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_expired_receipts_complete_once_without_points_and_late_confirmation_cannot_earn(): void
    {
        $this->freezeTime();
        $shipper = User::factory()->create();
        $customer = User::factory()->create(['loyalty_points' => 5]);
        $expired = $this->makeDeliveringOrder($shipper);
        $recent = $this->makeDeliveringOrder($shipper);
        $lateRequest = $this->makeDeliveringOrder($shipper);
        $expired->forceFill(['status' => 'DELIVERED', 'customer_id' => $customer->id, 'delivered_at' => now()->subHours(24)])->save();
        $recent->forceFill(['status' => 'DELIVERED', 'customer_id' => $customer->id, 'delivered_at' => now()->subHours(23)])->save();

        $this->artisan('orders:complete-expired-receipts')->assertSuccessful();
        $this->artisan('orders:complete-expired-receipts')->assertSuccessful();
        $this->assertSame('COMPLETED', $expired->fresh()->status);
        $this->assertNotNull($expired->fresh()->completed_at);
        $this->assertNull($expired->fresh()->customer_received_at);
        $this->assertSame(1, DB::table('order_events')->where('order_id', $expired->id)->where('event', 'RECEIPT_AUTO_COMPLETED')->count());
        $this->assertSame('DELIVERED', $recent->fresh()->status);

        $lateRequest->forceFill(['status' => 'DELIVERED', 'customer_id' => $customer->id, 'delivered_at' => now()->subHours(25)])->save();
        $this->actingAs($customer);
        foreach ([$expired, $lateRequest] as $order) {
            $this->postJson("/api/orders/me/{$order->id}/confirm-receipt")->assertOk()
                ->assertJsonPath('data.status', 'COMPLETED')->assertJsonPath('data.customer_received_at', null)
                ->assertJsonPath('data.points_awarded', 0)->assertJsonPath('loyalty_points', 5);
            $this->assertDatabaseMissing('loyalty_point_ledger', ['order_id' => $order->id]);
        }

        $this->postJson("/api/orders/me/{$recent->id}/confirm-receipt")->assertOk()
            ->assertJsonPath('data.status', 'COMPLETED')->assertJsonPath('data.points_awarded', 10);
        $this->assertDatabaseHas('loyalty_point_ledger', ['order_id' => $recent->id, 'points' => 10]);
    }

    public function test_issue_pauses_delivery_until_manager_allows_retry(): void
    {
        $shipper = User::factory()->create();
        $manager = User::factory()->create();
        $order = $this->makeDeliveringOrder($shipper);
        $service = app(OnlineOrderService::class);

        $service->deliveryIssue($shipper, $order->id, 'Khách không nghe máy.');
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'DELIVERING',
            'delivery_issue_status' => 'OPEN']);
        try {
            $service->delivered($shipper, $order->id);
            $this->fail('Không được xác nhận giao khi sự cố chưa được xử lý.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $service->resolveDeliveryIssue($manager, $order->id, 'RETRY');
        $this->assertDatabaseHas('orders', ['id' => $order->id,
            'status' => 'DELIVERING', 'delivery_issue_status' => 'RESOLVED']);
        $service->delivered($shipper, $order->id);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'DELIVERED']);
    }

    public function test_manager_can_end_failed_cod_delivery_without_collecting_payment(): void
    {
        $shipper = User::factory()->create();
        $manager = User::factory()->create();
        $order = $this->makeDeliveringOrder($shipper);
        $customer = User::factory()->create();
        $order->forceFill(['customer_id' => $customer->id])->save();
        $service = app(OnlineOrderService::class);

        $service->deliveryIssue($shipper, $order->id, 'Không liên lạc được với khách hàng.');
        $service->resolveDeliveryIssue($manager, $order->id, 'FAIL');

        $this->assertDatabaseHas('orders', ['id' => $order->id,
            'status' => 'CANCELLED', 'delivery_issue_status' => 'FAILED', 'customer_refused_delivery' => false]);
        $this->assertDatabaseHas('invoices', ['order_id' => $order->id,
            'status' => 'FAILED', 'paid_amount' => 0]);
        $this->assertDatabaseHas('users', ['id' => $customer->id, 'cod_blocked' => false, 'cod_penalty_pending' => false]);
        $this->assertDatabaseMissing('payments', ['invoice_id' => DB::table('invoices')->where('order_id', $order->id)->value('id'),
            'status' => 'SUCCESS']);
        $service->confirmDeliveryReturn($shipper, $order->id);
        $this->assertNotNull(Order::findOrFail($order->id)->delivery_returned_at);
    }

    public function test_prepaid_real_payment_stays_paid_until_refund_is_confirmed(): void
    {
        $shipper = User::factory()->create();
        $manager = User::factory()->create();
        $order = $this->makeDeliveringOrder($shipper);
        $order->forceFill(['payment_method' => 'PREPAID'])->save();
        $invoiceId = DB::table('invoices')->where('order_id', $order->id)->value('id');
        DB::table('invoices')->where('id', $invoiceId)->update(['status' => 'PAID', 'paid_amount' => 100000]);
        DB::table('payments')->insert([
            'invoice_id' => $invoiceId, 'method' => 'ONLINE_GATEWAY',
            'provider' => 'vnpay', 'amount' => 100000, 'status' => 'SUCCESS',
            'is_simulated' => false, 'processed_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $service = app(OnlineOrderService::class);
        $service->deliveryIssue($shipper, $order->id, 'Không gặp được khách.');
        $service->resolveDeliveryIssue($manager, $order->id, 'FAIL');

        $this->assertDatabaseHas('orders', ['id' => $order->id,
            'status' => 'CANCELLED', 'delivery_issue_status' => 'FAILED']);
        $this->assertDatabaseHas('invoices', ['id' => $invoiceId, 'status' => 'PAID', 'paid_amount' => 100000]);
        $this->assertDatabaseHas('order_cancellation_requests', [
            'order_id' => $order->id, 'status' => 'APPROVED',
        ]);
        $service->confirmSandboxRefund($manager, $order->id);
        $this->assertDatabaseHas('invoices', ['id' => $invoiceId, 'status' => 'REFUNDED', 'paid_amount' => 0]);
    }

    public function test_prepaid_refusal_keeps_payment_without_extra_penalty(): void
    {
        $shipper = User::factory()->create();
        $manager = User::factory()->create();
        $customer = User::factory()->create(['loyalty_points' => 7]);
        $order = $this->makeDeliveringOrder($shipper);
        $order->forceFill(['customer_id' => $customer->id, 'payment_method' => 'PREPAID'])->save();
        $invoiceId = DB::table('invoices')->where('order_id', $order->id)->value('id');
        DB::table('invoices')->where('id', $invoiceId)->update(['status' => 'PAID', 'paid_amount' => 100000]);
        DB::table('payments')->insert([
            'invoice_id' => $invoiceId, 'method' => 'ONLINE_GATEWAY', 'provider' => 'vnpay',
            'amount' => 100000, 'status' => 'SUCCESS', 'is_simulated' => false,
            'processed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $service = app(OnlineOrderService::class);
        $service->deliveryIssue($shipper, $order->id, 'Khách hàng từ chối nhận đơn.');
        $service->resolveDeliveryIssue($manager, $order->id, 'FAIL');

        $this->assertTrue($order->fresh()->customer_refused_delivery);
        $this->assertDatabaseHas('users', ['id' => $customer->id,
            'cod_blocked' => false, 'cod_penalty_pending' => false, 'loyalty_points' => 7]);
        $this->assertDatabaseMissing('loyalty_point_ledger', ['user_id' => $customer->id, 'order_id' => $order->id]);
        $this->assertDatabaseHas('invoices', ['id' => $invoiceId, 'status' => 'PAID', 'paid_amount' => 100000]);
        $this->assertDatabaseHas('payments', ['invoice_id' => $invoiceId, 'status' => 'SUCCESS']);
        $this->assertDatabaseMissing('order_cancellation_requests', ['order_id' => $order->id]);
    }

    public function test_refused_cod_order_blocks_future_cod_checkout(): void
    {
        Http::fake(['router.project-osrm.org/*' => Http::response([
            'code' => 'Ok', 'routes' => [['distance' => 500, 'duration' => 120]],
        ])]);
        $deliveryQuote = [
            'order_type' => 'ONLINE',
            'delivery_latitude' => config('checkout.latitude'),
            'delivery_longitude' => config('checkout.longitude'),
        ];
        $shipper = User::factory()->create();
        $manager = User::factory()->create();
        $customer = User::factory()->create(['loyalty_points' => 20]);
        $order = $this->makeDeliveringOrder($shipper);
        $order->forceFill(['customer_id' => $customer->id])->save();

        $service = app(OnlineOrderService::class);
        $service->deliveryIssue($shipper, $order->id, 'Khách hàng từ chối nhận đơn.');
        $service->resolveDeliveryIssue($manager, $order->id, 'FAIL');

        $this->assertDatabaseHas('users', ['id' => $customer->id,
            'cod_blocked' => true, 'cod_penalty_pending' => true, 'loyalty_points' => 10]);
        $this->assertDatabaseHas('loyalty_point_ledger', ['order_id' => $order->id,
            'points' => -10, 'balance_after' => 10]);
        $this->actingAs($customer)->postJson('/api/checkout/quote', [
            ...$deliveryQuote, 'payment_method' => 'PREPAID',
        ])->assertOk()->assertJsonPath('cod_penalty_fee', 20000)->assertJsonPath('total', 20000 + (int) config('checkout.base_fee'));
        $this->postJson('/api/checkout/quote', [
            ...$deliveryQuote, 'payment_method' => 'COD',
        ])->assertStatus(422);
        $cartService = app(CartService::class);
        $cart = $cartService->getOrCreateCart($customer);
        try {
            $cartService->checkout($customer, 'ONLINE', 'COD', null, (string) \Illuminate\Support\Str::uuid(), (int) $cart->version);
            $this->fail('COD phải bị chặn sau khi khách từ chối nhận đơn.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
        $nextOrder = $this->makeDeliveringOrder($shipper);
        $nextOrder->forceFill([
            'customer_id' => $customer->id, 'payment_method' => 'PREPAID',
            'cod_penalty_fee' => 20000, 'total_amount' => 120000,
        ])->save();
        $invoice = DB::table('invoices')->where('order_id', $nextOrder->id)->first();
        DB::table('invoices')->where('id', $invoice->id)->update(['total_amount' => 120000]);
        $service->settleInvoice($nextOrder, DB::table('invoices')->where('id', $invoice->id)->first());
        $this->assertDatabaseHas('users', ['id' => $customer->id,
            'cod_blocked' => true, 'cod_penalty_pending' => false]);
        $this->actingAs($customer)->postJson('/api/checkout/quote', [
            ...$deliveryQuote, 'payment_method' => 'PREPAID',
        ])->assertOk()->assertJsonPath('cod_penalty_fee', 0);
    }

    public function test_manager_can_confirm_cod_refusal_after_a_generic_issue(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $shipper = User::factory()->create(['is_active' => true]);
        $shipper->roles()->attach(DB::table('roles')->where('code', 'SHIPPER')->value('id'));
        $manager = User::factory()->create(['is_active' => true]);
        $manager->roles()->attach(DB::table('roles')->where('code', 'MANAGER')->value('id'));
        $customer = User::factory()->create(['loyalty_points' => 20]);
        $order = $this->makeDeliveringOrder($shipper);
        $order->forceFill(['customer_id' => $customer->id, 'arrived_at' => null])->save();

        $issue = 'Không liên lạc được với khách hàng.';
        $resolveUrl = "/api/staff/online-orders/{$order->id}/delivery-issue/resolve";
        $action = ['action' => 'FAIL_CUSTOMER_REFUSED'];
        $this->actingAs($shipper)->postJson("/api/staff/deliveries/{$order->id}/issue", ['reason' => $issue])->assertConflict()
            ->assertJsonPath('message', 'Cần xác nhận đã tới điểm giao trước khi báo cáo sự cố.');
        $this->assertDatabaseMissing('order_events', ['order_id' => $order->id, 'event' => 'DELIVERY_ISSUE']);
        $this->postJson("/api/staff/deliveries/{$order->id}/arrived")->assertOk();
        $this->postJson("/api/staff/deliveries/{$order->id}/issue", ['reason' => $issue])->assertOk();
        $this->postJson($resolveUrl, $action)->assertForbidden();
        $this->assertFalse($customer->fresh()->cod_blocked);

        $this->actingAs($manager)->postJson($resolveUrl, $action)->assertOk()
            ->assertJsonPath('data.delivery_issue', 'Khách hàng từ chối nhận đơn.')
            ->assertJsonPath('data.delivery_issue_status', 'FAILED')
            ->assertJsonPath('data.customer_refused_delivery', true)
            ->assertJsonPath('data.delivery_cash_flow', null);
        $this->postJson($resolveUrl, $action)->assertConflict();
        $this->assertDatabaseHas('order_events', ['order_id' => $order->id, 'event' => 'DELIVERY_ISSUE', 'note' => $issue]);
        $this->assertDatabaseHas('users', ['id' => $customer->id,
            'cod_blocked' => true, 'cod_penalty_pending' => true, 'loyalty_points' => 10]);
        $this->actingAs($customer)->postJson('/api/checkout/quote', [
            'order_type' => 'ONLINE', 'payment_method' => 'COD',
            'delivery_latitude' => config('checkout.latitude'), 'delivery_longitude' => config('checkout.longitude'),
        ])->assertUnprocessable();
    }

    public function test_existing_issue_before_pickup_can_still_be_resolved_without_return(): void
    {
        $shipper = User::factory()->create();
        $manager = User::factory()->create();
        $order = $this->makeDeliveringOrder($shipper);
        $order->forceFill([
            'picked_up_at' => null, 'arrived_at' => null,
            'delivery_issue' => 'Phương tiện gặp sự cố.', 'delivery_issue_status' => 'OPEN',
        ])->save();

        $service = app(OnlineOrderService::class);
        $service->resolveDeliveryIssue($manager, $order->id, 'FAIL');

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'delivery_issue_status' => 'FAILED', 'delivery_returned_at' => null]);
    }

    public function test_cashier_can_distinguish_refused_and_cancelled_orders_and_cannot_collect_either(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $cashier = User::factory()->create(['is_active' => true]);
        $cashier->roles()->attach(DB::table('roles')->where('code', 'CASHIER')->value('id'));
        $shipper = User::factory()->create();
        $manager = User::factory()->create();
        $refused = $this->makeDeliveringOrder($shipper);
        $cancelled = $this->makeDeliveringOrder($shipper);
        $cancelled->update(['status' => 'CANCELLED']);
        $refusedInvoice = DB::table('invoices')->where('order_id', $refused->id)->value('id');
        $cancelledInvoice = DB::table('invoices')->where('order_id', $cancelled->id)->value('id');
        $service = app(OnlineOrderService::class);
        $service->deliveryIssue($shipper, $refused->id, 'Khách hàng từ chối nhận đơn.');

        $payment = ['method' => 'CASH', 'amount' => 100000];
        $this->actingAs($cashier)->patchJson("/api/staff/invoices/{$refusedInvoice}/pay", $payment)
            ->assertUnprocessable()->assertJsonPath('errors.amount.0', 'Đơn có sự cố giao hàng đang chờ xử lý.');
        $service->resolveDeliveryIssue($manager, $refused->id, 'FAIL');

        $list = collect($this->getJson('/api/staff/invoices')->assertOk()->json('data'))->keyBy('order_id');
        $this->assertTrue($list[$refused->id]['customer_refused_delivery']);
        $this->assertFalse($list[$cancelled->id]['customer_refused_delivery']);
        foreach ([$refusedInvoice => true, $cancelledInvoice => false] as $invoiceId => $refusedDelivery) {
            $this->getJson("/api/staff/invoices/{$invoiceId}")->assertOk()
                ->assertJsonPath('data.customer_refused_delivery', $refusedDelivery)
                ->assertJsonPath('data.order_status', 'CANCELLED')
                ->assertJsonPath('data.due', 0);
            $this->patchJson("/api/staff/invoices/{$invoiceId}/pay", $payment)->assertUnprocessable();
            $this->assertDatabaseMissing('payments', ['invoice_id' => $invoiceId]);
        }
    }

    private function makeDeliveringOrder(User $shipper): Order
    {
        $order = Order::create([
            'code' => 'ISSUE-'.uniqid(), 'order_type' => 'ONLINE',
            'status' => 'DELIVERING',
            'payment_method' => 'COD', 'subtotal' => 100000, 'total_amount' => 100000,
            'placed_at' => now(),
        ]);
        $order->forceFill(['shipper_id' => $shipper->id, 'picked_up_at' => now(), 'arrived_at' => now()])->save();
        DB::table('invoices')->insert([
            'code' => 'HD-ISSUE-'.$order->id, 'order_id' => $order->id,
            'subtotal' => 100000, 'total_amount' => 100000,
            'status' => 'UNPAID', 'paid_amount' => 0,
            'issued_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        return $order;
    }
}
