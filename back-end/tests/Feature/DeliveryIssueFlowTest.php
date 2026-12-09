<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Services\OnlineOrderService;
use App\Services\CartService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DeliveryIssueFlowTest extends TestCase
{
    use RefreshDatabase;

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
        $service = app(OnlineOrderService::class);

        $service->deliveryIssue($shipper, $order->id, 'Khách từ chối nhận đơn.');
        $service->resolveDeliveryIssue($manager, $order->id, 'FAIL');

        $this->assertDatabaseHas('orders', ['id' => $order->id,
            'status' => 'CANCELLED', 'delivery_issue_status' => 'FAILED']);
        $this->assertDatabaseHas('invoices', ['order_id' => $order->id,
            'status' => 'FAILED', 'paid_amount' => 0]);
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

    public function test_failure_before_pickup_does_not_require_returning_goods(): void
    {
        $shipper = User::factory()->create();
        $manager = User::factory()->create();
        $order = $this->makeDeliveringOrder($shipper);
        $order->forceFill(['picked_up_at' => null, 'arrived_at' => null])->save();

        $service = app(OnlineOrderService::class);
        $service->deliveryIssue($shipper, $order->id, 'Phương tiện gặp sự cố.');
        $service->resolveDeliveryIssue($manager, $order->id, 'FAIL');

        $this->assertNull(Order::findOrFail($order->id)->delivery_returned_at);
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
