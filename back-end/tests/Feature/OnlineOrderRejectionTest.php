<?php

namespace Tests\Feature;

use App\Models\{Order, Payment, User};
use App\Services\OnlineOrderService;
use App\Services\Payment\VNPayService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OnlineOrderRejectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_sales_combines_orders_and_payment_status_without_duplicate_orders(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $manager = User::factory()->create(['is_active' => true]);
        $manager->roles()->attach(DB::table('roles')->where('code', 'MANAGER')->value('id'));
        $order = Order::create([
            'code' => 'ORD-UNIFIED-SALES', 'order_type' => 'ONLINE', 'status' => 'CANCELLED',
            'subtotal' => 100000, 'total_amount' => 100000, 'placed_at' => now(),
        ]);
        $order->forceFill(['customer_refused_delivery' => true])->save();
        Order::create([
            'code' => 'ORD-NO-INVOICE', 'order_type' => 'COUNTER', 'status' => 'PENDING',
            'subtotal' => 50000, 'total_amount' => 50000, 'placed_at' => now(),
        ]);
        DB::table('invoices')->insert([
            ['order_id' => $order->id, 'code' => 'HD-OLDER', 'status' => 'FAILED', 'total_amount' => 100000, 'paid_amount' => 0],
            ['order_id' => $order->id, 'code' => 'HD-NEWER', 'status' => 'PENDING', 'total_amount' => 100000, 'paid_amount' => 40000],
        ]);

        $url = '/api/staff/dashboard/sales';
        $this->actingAs($manager)->getJson($url)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('summary.count', 2)->assertJsonPath('summary.total', 150000)->assertJsonPath('summary.paid', 40000);
        $this->getJson($url.'?payment_status=PARTIAL&status=CANCELLED&order_type=ONLINE&search=HD-OLDER')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $order->id)
            ->assertJsonPath('data.0.invoice_code', 'HD-NEWER')->assertJsonPath('data.0.invoice_count', 2)
            ->assertJsonPath('data.0.status', 'CANCELLED')->assertJsonPath('data.0.payment_status', 'PARTIAL')
            ->assertJsonPath('data.0.customer_refused_delivery', true);
        $this->getJson($url.'?payment_status=NO_INVOICE&order_type=COUNTER')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'ORD-NO-INVOICE');

        $order->forceFill(['status' => 'COMPLETED', 'customer_refused_delivery' => false])->save();
        DB::table('invoices')->where('order_id', $order->id)->update(['status' => 'PAID', 'paid_amount' => 100000]);
        $invoice = DB::table('invoices')->where('code', 'HD-NEWER')->first();
        $this->postJson("/api/staff/invoices/export-order/{$order->id}", ['invoice_id' => $invoice->id])
            ->assertOk()->assertJsonPath('data.code', 'HD-NEWER');
    }

    public function test_manager_can_reject_pending_vnpay_order_and_refund_late_payment(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $manager = User::factory()->create(['is_active' => true]);
        $manager->roles()->attach(DB::table('roles')->where('code', 'MANAGER')->value('id'));
        $customer = User::factory()->create();
        $order = Order::create([
            'code' => 'ORD-REJECTION', 'order_type' => 'ONLINE', 'customer_id' => $customer->id,
            'status' => 'PENDING', 'payment_method' => 'PREPAID', 'placed_at' => now(),
            'subtotal' => 110000, 'discount_amount' => 0, 'total_amount' => 110000,
        ]);
        app(OnlineOrderService::class)->createInvoice($order);
        $payment = Payment::create([
            'invoice_id' => DB::table('invoices')->where('order_id', $order->id)->value('id'),
            'provider' => 'vnpay', 'method' => 'ONLINE_GATEWAY', 'amount' => 110000,
            'payment_code' => 'VNP-REJECTION', 'status' => 'PENDING', 'is_simulated' => false,
        ]);

        $url = "/api/staff/online-orders/{$order->id}/reject";
        $reason = 'Nhà hàng hết món.';
        $this->actingAs($manager)->postJson($url, ['reason' => $reason])->assertOk()->assertJsonPath('data.status', 'CANCELLED');
        $this->postJson($url, ['reason' => $reason])->assertOk();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'cancellation_reason' => $reason]);
        $this->assertDatabaseCount('order_events', 1);
        $this->assertSame('PENDING', $payment->fresh()->status);
        $this->assertDatabaseCount('order_cancellation_requests', 0);

        config(['vnpay.tmn_code' => 'MERCHANT', 'vnpay.hash_secret' => 'test-secret']);
        $callback = [
            'vnp_TmnCode' => 'MERCHANT', 'vnp_TxnRef' => $payment->payment_code,
            'vnp_Amount' => '11000000', 'vnp_ResponseCode' => '00',
            'vnp_TransactionStatus' => '00', 'vnp_TransactionNo' => '123456',
        ];
        $callback['vnp_SecureHash'] = app(VNPayService::class)->signature($callback);
        $this->getJson('/api/payments/vnpay/ipn?'.http_build_query($callback))->assertJsonPath('RspCode', '00');
        $this->assertSame('CANCELLED', $order->fresh()->status);
        $this->assertSame('SUCCESS', $payment->fresh()->status);
        $this->assertDatabaseHas('invoices', ['id' => $payment->invoice_id, 'status' => 'PAID', 'paid_amount' => 110000]);
        $this->assertDatabaseHas('order_cancellation_requests', ['order_id' => $order->id, 'status' => 'APPROVED']);
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $customer->id,
            'deduplication_key' => "ORDER_CANCELLED_REFUND_PENDING:{$order->id}:{$customer->id}",
        ]);

        DB::table('orders')->insert(array_map(fn ($index) => [
            'code' => 'ORD-NEW-'.$index, 'order_type' => 'ONLINE', 'status' => 'PENDING',
            'subtotal' => 100000, 'total_amount' => 100000, 'placed_at' => now()->addMinute(),
        ], range(1, 100)));
        $listed = collect($this->getJson('/api/staff/online-orders')->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($listed[$order->id]['refund_pending']);
        $this->assertSame('vnpay', $listed[$order->id]['payment']['provider']);
        $sales = "/api/staff/dashboard/sales?search={$order->code}";
        $this->getJson($sales.'&payment_status=REFUND_PENDING')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'CANCELLED')->assertJsonPath('data.0.payment_status', 'REFUND_PENDING');

        app(OnlineOrderService::class)->confirmSandboxRefund($manager, $order->id);
        $this->assertSame('REFUNDED', $payment->fresh()->status);
        $this->getJson($sales.'&payment_status=REFUND_PENDING')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($sales.'&payment_status=REFUNDED')->assertOk()->assertJsonPath('data.0.payment_status', 'REFUNDED');
        $this->assertNotContains($order->id, array_column($this->getJson('/api/staff/online-orders')->assertOk()->json('data'), 'id'));
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $customer->id,
            'deduplication_key' => "ORDER_REFUND_COMPLETED:{$order->id}:{$customer->id}",
        ]);
    }
}
