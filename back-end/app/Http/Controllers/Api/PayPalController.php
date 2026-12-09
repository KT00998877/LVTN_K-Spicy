<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\Payment\PayPalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PayPalController extends Controller
{
    public function create(Request $request, PayPalService $service)
    {
        $data = $request->validate([
            'order_id' => ['required', 'integer'],
            'platform' => ['nullable', 'in:web,mobile'],
        ]);
        $payment = $service->create($request->user(), $data['order_id'], $data['platform'] ?? 'web');

        return response()->json(['payment_code' => $payment->payment_code, 'payment_url' => $payment->payment_url]);
    }

    public function mobileReturn(Request $request)
    {
        $code = $request->query('payment_code');
        abort_unless(is_string($code) && preg_match('/^PPL[a-f0-9]{32}$/D', $code), 404);
        $payment = Payment::where('provider', 'paypal')->where('payment_code', $code)->firstOrFail();
        abort_unless(($payment->raw_response['platform'] ?? 'web') === 'mobile', 404);
        $orderId = DB::table('invoices')->where('id', $payment->invoice_id)->value('order_id');
        abort_unless($orderId, 404);
        $appUrl = config('vnpay.mobile_scheme', 'micay').'://payment/return?'.http_build_query([
            'provider' => 'paypal',
            'code' => $code,
            'order_id' => $orderId,
            'cancelled' => $request->query('cancelled') === '1' ? '1' : null,
        ], '', '&', PHP_QUERY_RFC3986);

        return response()->view('payments.mobile-return', ['appUrl' => $appUrl])
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function resolve(Request $request, string $code, PayPalService $service)
    {
        $data = $request->validate(['token' => ['nullable', 'string', 'max:100'], 'cancelled' => ['sometimes', 'boolean']]);

        return response()->json($service->resolve($request->user(), $code, $data['token'] ?? null, $request->boolean('cancelled')))
            ->header('Cache-Control', 'no-store, private');
    }
}
