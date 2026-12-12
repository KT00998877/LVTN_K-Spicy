<?php

namespace Tests\Feature;

use App\Models\{Order, Payment, User};
use App\Services\OnlineOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\{DB, Http};
use Tests\TestCase;

class PayPalSandboxTest extends TestCase
{
    use RefreshDatabase;

    private const APPROVAL = 'https://www.sandbox.paypal.com/checkoutnow?token=SANDBOX-ORDER';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'paypal.client_id' => 'test-id', 'paypal.client_secret' => 'test-secret',
            'paypal.frontend_url' => 'http://localhost:5173', 'paypal.sandbox_vnd_per_usd' => 25000,
        ]);
        Http::preventStrayRequests();
    }

    public function test_approved_order_settles_once_and_can_be_refunded_by_the_manager(): void
    {
        $owner = User::factory()->create();
        $order = $this->createOrder($owner);
        $captures = 0;
        $refunds = 0;
        $this->gateway('APPROVED', function () use (&$captures) {
            $captures++;
            return ['id' => 'SANDBOX-CAPTURE', 'status' => 'COMPLETED', 'amount' => ['currency_code' => 'USD', 'value' => '2.00']];
        }, function () use (&$refunds) { $refunds++; });

        $code = $this->actingAs($owner)->postJson('/api/payments/paypal/create', ['order_id' => $order->id])->assertOk()
            ->assertJsonPath('payment_url', self::APPROVAL)->json('payment_code');
        $this->postJson('/api/payments/paypal/create', ['order_id' => $order->id])->assertOk()
            ->assertJsonPath('payment_url', "http://localhost:5173/payment/paypal/result?payment_code={$code}&token=SANDBOX-ORDER");
        $this->assertDatabaseHas('invoices', ['order_id' => $order->id, 'status' => 'UNPAID']);

        $url = "/api/payments/paypal/{$code}/resolve";
        $this->actingAs(User::factory()->create())->postJson($url, ['token' => 'SANDBOX-ORDER'])->assertNotFound();
        $this->actingAs($owner)->postJson($url, ['token' => 'wrong'])->assertUnprocessable();
        $this->postJson($url)->assertOk()->assertJsonPath('status', 'pending');
        $this->postJson($url, ['token' => 'SANDBOX-ORDER'])->assertOk()
            ->assertJsonPath('status', 'paid')->assertJsonPath('sandbox_amount', '2.00')
            ->assertJsonPath('transaction_id', 'SANDBOX-CAPTURE');
        $this->postJson($url, ['token' => 'SANDBOX-ORDER'])->assertOk()->assertJsonPath('status', 'paid');
        $this->assertSame(1, $captures);
        $this->assertDatabaseHas('invoices', ['order_id' => $order->id, 'status' => 'PAID', 'paid_amount' => 50000]);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'PENDING']);

        $this->postJson("/api/orders/me/{$order->id}/cancel", ['reason' => 'Khách đổi ý'])->assertSuccessful();
        $manager = User::factory()->create();
        $orders = app(OnlineOrderService::class);
        $orders->approveCancellation($manager, $order->id);
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $owner->id,
            'deduplication_key' => "ORDER_CANCELLED_REFUND_PENDING:{$order->id}:{$owner->id}",
        ]);
        $completed = DB::table('notifications')->where('deduplication_key', "ORDER_REFUND_COMPLETED:{$order->id}:{$owner->id}");
        $this->assertFalse($completed->exists());

        $orders->confirmSandboxRefund($manager, $order->id);
        $orders->confirmSandboxRefund($manager, $order->id);
        $this->assertSame(1, $refunds);
        $this->assertDatabaseHas('invoices', ['order_id' => $order->id, 'status' => 'REFUNDED', 'paid_amount' => 0]);
        $this->assertSame(1, $completed->count());
        $message = json_decode($completed->value('data'), true)['message'];
        $this->assertStringContainsString("Đơn hàng {$order->code} đã bị hủy.", $message);
        $this->assertStringContainsString('Tiền đã được hoàn về tài khoản thanh toán ban đầu.', $message);
        $this->assertStringContainsString('xin lỗi vì sự bất tiện này và cảm ơn quý khách', $message);
    }

    public function test_rejecting_a_paid_order_notifies_the_owner_that_refund_is_pending(): void
    {
        $owner = User::factory()->create();
        $order = $this->createOrder($owner);
        $this->gateway('APPROVED', fn () => [
            'id' => 'SANDBOX-CAPTURE', 'status' => 'COMPLETED', 'amount' => ['currency_code' => 'USD', 'value' => '2.00'],
        ]);
        $code = $this->actingAs($owner)->postJson('/api/payments/paypal/create', ['order_id' => $order->id])
            ->assertOk()->json('payment_code');
        $this->postJson("/api/payments/paypal/{$code}/resolve", ['token' => 'SANDBOX-ORDER'])
            ->assertOk()->assertJsonPath('status', 'paid');

        app(OnlineOrderService::class)->reject(User::factory()->create(), $order->id, 'Nhà hàng hết món.');

        $this->assertSame('CANCELLED', $order->fresh()->status);
        $this->assertDatabaseHas('invoices', ['order_id' => $order->id, 'status' => 'PAID', 'paid_amount' => 50000]);
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $owner->id,
            'deduplication_key' => "ORDER_CANCELLED_REFUND_PENDING:{$order->id}:{$owner->id}",
        ]);
        $this->assertDatabaseMissing('notifications', ['deduplication_key' => "ORDER_REFUND_COMPLETED:{$order->id}:{$owner->id}"]);
    }

    public function test_approved_payment_is_not_captured_after_manager_rejects_the_order(): void
    {
        $owner = User::factory()->create();
        $order = $this->createOrder($owner);
        $this->gateway('APPROVED', fn () => $this->fail('A rejected order must not capture payment.'));
        $code = $this->actingAs($owner)->postJson('/api/payments/paypal/create', ['order_id' => $order->id])
            ->assertOk()->json('payment_code');

        app(OnlineOrderService::class)->reject(User::factory()->create(), $order->id, 'Nhà hàng hết món.');

        $this->postJson("/api/payments/paypal/{$code}/resolve", ['token' => 'SANDBOX-ORDER'])->assertOk()
            ->assertJsonPath('status', 'pending')->assertJsonPath('order_status', 'CANCELLED');
        $this->assertDatabaseHas('invoices', ['order_id' => $order->id, 'status' => 'UNPAID', 'paid_amount' => 0]);
    }

    public function test_unapproved_payment_can_be_cancelled_and_retried(): void
    {
        $owner = User::factory()->create();
        $order = $this->createOrder($owner);
        $this->gateway('PAYER_ACTION_REQUIRED', fn () => throw new \LogicException('Unexpected capture'));

        $this->actingAs($owner);
        $code = $this->postJson('/api/payments/paypal/create', ['order_id' => $order->id])->assertOk()->json('payment_code');
        $this->postJson('/api/payments/paypal/create', ['order_id' => $order->id])->assertOk()->assertJsonPath('payment_code', $code);
        $this->postJson("/api/payments/paypal/{$code}/resolve", ['cancelled' => true])->assertOk()
            ->assertJsonPath('status', 'cancelled')->assertJsonPath('can_retry', true);
        $this->assertDatabaseHas('invoices', ['order_id' => $order->id, 'status' => 'UNPAID']);
        $retry = $this->postJson('/api/payments/paypal/create', ['order_id' => $order->id])->assertOk()->json('payment_code');
        $this->assertNotSame($code, $retry);
    }

    public function test_a_capture_with_the_wrong_amount_cannot_settle_an_invoice(): void
    {
        $owner = User::factory()->create();
        $order = $this->createOrder($owner);
        $this->gateway('APPROVED', fn () => [
            'id' => 'SANDBOX-CAPTURE', 'status' => 'COMPLETED', 'amount' => ['currency_code' => 'USD', 'value' => '1.00'],
        ]);

        $code = $this->actingAs($owner)->postJson('/api/payments/paypal/create', ['order_id' => $order->id])->assertOk()->json('payment_code');
        $this->postJson("/api/payments/paypal/{$code}/resolve", ['token' => 'SANDBOX-ORDER'])->assertConflict();
        $this->assertDatabaseHas('invoices', ['order_id' => $order->id, 'status' => 'UNPAID', 'paid_amount' => 0]);
    }

    public function test_mobile_return_only_opens_the_app_and_the_owner_can_complete_after_approval(): void
    {
        config(['services.vnpay.return_url_mobile' => 'https://shop.example/api/payments/vnpay/return']);
        $owner = User::factory()->create();
        $order = $this->createOrder($owner);
        $captures = 0;
        $this->gateway('APPROVED', function () use (&$captures) {
            $captures++;
            return ['id' => 'SANDBOX-CAPTURE', 'status' => 'COMPLETED', 'amount' => ['currency_code' => 'USD', 'value' => '2.00']];
        });

        $code = $this->actingAs($owner)->postJson('/api/payments/paypal/create', [
            'order_id' => $order->id, 'platform' => 'mobile',
        ])->assertOk()->json('payment_code');
        $this->postJson('/api/payments/paypal/create', ['order_id' => $order->id])->assertConflict();
        $this->get("/api/payments/paypal/return?payment_code={$code}&token=SANDBOX-ORDER")
            ->assertOk()
            ->assertSee("micay://payment/return?provider=paypal&code={$code}&order_id={$order->id}")
            ->assertDontSee('SANDBOX-ORDER');
        $this->assertSame(0, $captures);
        $this->assertDatabaseHas('invoices', ['order_id' => $order->id, 'status' => 'UNPAID']);

        $resolve = "/api/payments/paypal/{$code}/resolve";
        $this->actingAs(User::factory()->create())->postJson($resolve)->assertNotFound();
        $this->actingAs($owner)->postJson($resolve)->assertOk()->assertJsonPath('status', 'paid');
        $this->postJson($resolve)->assertOk()->assertJsonPath('status', 'paid');
        $this->assertSame(1, $captures);
    }

    public function test_mobile_cancel_link_reaches_the_app_without_capturing(): void
    {
        config(['paypal.mobile_return_url' => 'https://shop.example/api/payments/paypal/return']);
        $owner = User::factory()->create();
        $order = $this->createOrder($owner);
        $this->gateway('PAYER_ACTION_REQUIRED', fn () => throw new \LogicException('Unexpected capture'));
        $code = $this->actingAs($owner)->postJson('/api/payments/paypal/create', [
            'order_id' => $order->id, 'platform' => 'mobile',
        ])->assertOk()->json('payment_code');

        $this->get("/api/payments/paypal/return?payment_code={$code}&cancelled=1")
            ->assertOk()
            ->assertSee("micay://payment/return?provider=paypal&code={$code}&order_id={$order->id}&cancelled=1");
        $this->postJson("/api/payments/paypal/{$code}/resolve", ['cancelled' => true])
            ->assertOk()->assertJsonPath('status', 'cancelled')->assertJsonPath('can_retry', true);
        $this->assertDatabaseHas('invoices', ['order_id' => $order->id, 'status' => 'UNPAID']);
    }

    private function createOrder(User $owner): Order
    {
        $order = Order::create([
            'code' => 'ORD-SANDBOX', 'order_type' => 'ONLINE', 'customer_id' => $owner->id,
            'status' => 'PENDING', 'payment_method' => 'PREPAID', 'placed_at' => now(),
            'subtotal' => 50000, 'discount_amount' => 0, 'total_amount' => 50000,
        ]);
        app(OnlineOrderService::class)->createInvoice($order);
        return $order;
    }

    private function gateway(string $status, callable $capture, ?callable $refund = null): void
    {
        Http::fake(function (Request $request) use ($status, $capture, $refund) {
            $this->assertSame('api-m.sandbox.paypal.com', parse_url($request->url(), PHP_URL_HOST));

            return match (parse_url($request->url(), PHP_URL_PATH)) {
                '/v1/oauth2/token' => Http::response(['access_token' => 'test-token']),
                '/v2/checkout/orders' => $this->createdPayment($request),
                '/v2/checkout/orders/SANDBOX-ORDER' => Http::response([
                    'id' => 'SANDBOX-ORDER', 'status' => $status, 'purchase_units' => [[
                        'custom_id' => Payment::latest('id')->value('payment_code'),
                        'amount' => ['currency_code' => 'USD', 'value' => '2.00'],
                    ]],
                ]),
                '/v2/checkout/orders/SANDBOX-ORDER/capture' => Http::response([
                    'id' => 'SANDBOX-ORDER', 'status' => 'COMPLETED',
                    'purchase_units' => [['payments' => ['captures' => [$capture()]]]],
                ]),
                '/v2/payments/captures/SANDBOX-CAPTURE/refund' => Http::response(['status' => 'COMPLETED', 'id' => ($refund)() ?? 'REFUND']),
            };
        });
    }

    private function createdPayment(Request $request)
    {
        $unit = $request['purchase_units'][0];
        $this->assertSame(['currency_code' => 'USD', 'value' => '2.00'], $unit['amount']);
        $this->assertTrue($request->hasHeader('PayPal-Request-Id', $unit['custom_id']));
        $context = $request['payment_source']['paypal']['experience_context'];
        $mobile = Payment::where('payment_code', $unit['custom_id'])->firstOrFail()->raw_response['platform'] === 'mobile';
        $returnUrl = ($mobile
            ? 'https://shop.example/api/payments/paypal/return'
            : 'http://localhost:5173/payment/paypal/result').'?payment_code='.$unit['custom_id'];
        $this->assertSame($returnUrl, $context['return_url']);
        $this->assertSame($returnUrl.'&cancelled=1', $context['cancel_url']);

        return Http::response(['id' => 'SANDBOX-ORDER', 'links' => [['rel' => 'payer-action', 'href' => self::APPROVAL]]], 201);
    }
}
