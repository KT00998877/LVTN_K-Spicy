<?php

namespace App\Services\Payment;

use App\Models\{Order, Payment, User};
use App\Services\{Money, OnlineOrderService};
use Illuminate\Http\Client\{ConnectionException, PendingRequest};
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Support\Str;

class PayPalService
{
    private const SANDBOX_API = 'https://api-m.sandbox.paypal.com';

    public function configured(): bool
    {
        return (bool) config('paypal.client_id') && (bool) config('paypal.client_secret')
            && (int) config('paypal.sandbox_vnd_per_usd') > 0;
    }

    public function sandboxAmount(string|int|float $amount): string
    {
        $rate = (int) config('paypal.sandbox_vnd_per_usd');
        abort_unless($rate > 0, 503, 'Tỷ giá PayPal Sandbox chưa được cấu hình.');

        return Money::decimal(intdiv(Money::minor($amount) + intdiv($rate, 2), $rate));
    }

    public function create(User $user, int $orderId, string $platform = 'web'): Payment
    {
        $mobileReturnUrl = $platform === 'mobile' ? $this->mobileReturnUrl() : null;
        $client = $this->client();
        // Commit the attempt and its idempotency key before calling PayPal.
        $attempt = DB::transaction(function () use ($user, $orderId, $platform) {
            $order = Order::where('customer_id', $user->id)->where('order_type', 'ONLINE')
                ->lockForUpdate()->findOrFail($orderId);
            $invoice = app(OnlineOrderService::class)->invoice($order);
            $this->assertUnpaid($order, $invoice);

            $pending = Payment::where('invoice_id', $invoice->id)->where('status', 'PENDING')->latest('id')->first();
            if ($pending) {
                abort_unless($pending->provider === 'paypal', 409, 'Đơn đang có giao dịch khác chờ xác nhận.');
                abort_unless(($pending->raw_response['platform'] ?? 'web') === $platform, 409,
                    'Giao dịch PayPal đang mở trên nền tảng khác. Vui lòng kiểm tra giao dịch ở đó.');
                return $pending;
            }

            $amount = $this->sandboxAmount($invoice->total_amount);
            abort_if($amount === '0.00', 422, 'Số tiền quá nhỏ để thanh toán qua PayPal Sandbox.');

            return Payment::create([
                'invoice_id' => $invoice->id, 'provider' => 'paypal', 'method' => 'ONLINE_GATEWAY',
                'payment_code' => 'PPL'.str_replace('-', '', (string) Str::uuid()), 'amount' => $invoice->total_amount,
                'status' => 'PENDING', 'is_simulated' => false, 'expired_at' => now()->addMinutes(30),
                'raw_response' => ['sandbox_amount' => $amount, 'platform' => $platform],
            ]);
        }, 3);

        $payment = DB::transaction(function () use ($client, $attempt, $orderId, $mobileReturnUrl) {
            $order = Order::lockForUpdate()->findOrFail($orderId);
            $invoice = app(OnlineOrderService::class)->invoice($order);
            $this->assertUnpaid($order, $invoice);
            $payment = Payment::lockForUpdate()->findOrFail($attempt->id);
            abort_unless($payment->status === 'PENDING', 409, 'Giao dịch đã kết thúc. Vui lòng thử lại.');
            $resultUrl = ($mobileReturnUrl ?? rtrim(config('paypal.frontend_url'), '/').'/payment/paypal/result')
                .'?payment_code='.$payment->payment_code;
            if ($payment->payment_url) {
                $remote = $this->getOrder($client, $payment);
                $status = $remote['status'] ?? null;
                if (in_array($status, ['APPROVED', 'COMPLETED'], true)) {
                    $payment->payment_url = $resultUrl.'&token='.rawurlencode($payment->transaction_ref);
                } elseif ($status === 'VOIDED' || ($this->awaitingApproval($remote) && $payment->expired_at?->isPast())) {
                    $payment->update(['status' => 'FAILED', 'response_code' => 'expired']);
                }
                return $payment;
            }

            $remote = $this->send($client->withHeader('PayPal-Request-Id', $payment->payment_code), 'POST', '/v2/checkout/orders', [
                'intent' => 'CAPTURE',
                'purchase_units' => [[
                    'custom_id' => $payment->payment_code,
                    'amount' => ['currency_code' => 'USD', 'value' => $payment->raw_response['sandbox_amount']],
                ]],
                'payment_source' => ['paypal' => ['experience_context' => [
                    'shipping_preference' => 'NO_SHIPPING', 'user_action' => 'PAY_NOW',
                    'return_url' => $resultUrl, 'cancel_url' => $resultUrl.'&cancelled=1',
                ]]],
            ]);
            $url = collect($remote['links'] ?? [])->first(fn ($link) => in_array($link['rel'] ?? null, ['payer-action', 'approve'], true))['href'] ?? null;
            abort_unless(is_string($url) && parse_url($url, PHP_URL_SCHEME) === 'https'
                && in_array(parse_url($url, PHP_URL_HOST), ['www.sandbox.paypal.com', 'sandbox.paypal.com'], true) && !empty($remote['id']),
                502, 'PayPal chưa trả về liên kết thanh toán.');

            $payment->update(['transaction_ref' => $remote['id'], 'payment_url' => $url]);
            return $payment;
        });
        abort_if($payment->status === 'FAILED', 409, 'Giao dịch PayPal  đã hết hạn. Vui lòng thử lại.');

        return $payment;
    }

    private function mobileReturnUrl(): string
    {
        $url = config('paypal.mobile_return_url');
        if (!$url) {
            $vnpayUrl = (string) config('services.vnpay.return_url_mobile');
            $url = str_ends_with($vnpayUrl, '/vnpay/return')
                ? substr($vnpayUrl, 0, -strlen('/vnpay/return')).'/paypal/return'
                : rtrim(config('app.url'), '/').'/api/payments/paypal/return';
        }
        abort_unless(filter_var($url, FILTER_VALIDATE_URL)
            && in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
            && parse_url($url, PHP_URL_QUERY) === null && parse_url($url, PHP_URL_FRAGMENT) === null,
            503, 'URL quay lại ứng dụng từ PayPal Sandbox chưa hợp lệ.');

        return $url;
    }

    public function resolve(User $user, string $code, ?string $token, bool $cancel): array
    {
        $attempt = Payment::where('provider', 'paypal')->where('payment_code', $code)->firstOrFail();
        $invoice = DB::table('invoices')->where('id', $attempt->invoice_id)->where('customer_id', $user->id)->first();
        abort_unless($invoice, 404);

        return DB::transaction(function () use ($attempt, $invoice, $token, $cancel) {
            $order = Order::lockForUpdate()->findOrFail($invoice->order_id);
            $invoice = DB::table('invoices')->where('id', $invoice->id)->lockForUpdate()->first();
            $payment = Payment::lockForUpdate()->findOrFail($attempt->id);
            abort_if($token !== null && $token !== $payment->transaction_ref, 422, 'Mã đơn PayPal không khớp.');
            if ($payment->status === 'PENDING' && $payment->transaction_ref) {
                // Mobile may resume without a browser callback. The authenticated owner
                // can finish only after PayPal confirms approval of this exact order.
                $canCapture = $token !== null || ($payment->raw_response['platform'] ?? 'web') === 'mobile';
                $cancel = $cancel || $order->status === 'CANCELLED';
                $this->resolvePending($order, $invoice, $payment, $canCapture && !$cancel, $cancel);
            }

            $status = match ($payment->status) {
                'SUCCESS' => 'paid', 'REFUNDED' => 'refunded',
                'FAILED' => $payment->response_code === 'cancelled' ? 'cancelled' : 'failed',
                default => 'pending',
            };
            return [
                'status' => $status, 'order_id' => $order->id, 'order_code' => $order->code, 'order_status' => $order->status,
                'amount' => (float) $payment->amount, 'sandbox_amount' => $payment->raw_response['sandbox_amount'],
                'transaction_id' => $payment->provider_transaction_id, 'paid_at' => $payment->paid_at,
                'can_retry' => $payment->status === 'FAILED' && $order->status === 'PENDING' && $invoice->status === 'UNPAID'
                    && !Payment::where('invoice_id', $invoice->id)->whereIn('status', ['PENDING', 'SUCCESS'])->exists(),
            ];
        });
    }

    private function resolvePending(Order $order, object $invoice, Payment $payment, bool $capture, bool $cancel): void
    {
        $client = $this->client();
        $path = '/v2/checkout/orders/'.rawurlencode($payment->transaction_ref);
        $remote = $this->getOrder($client, $payment);

        if ($capture && ($remote['status'] ?? null) === 'APPROVED') {
            $this->assertUnpaid($order, $invoice);
            $remote = $this->send($client->withHeader('PayPal-Request-Id', $payment->payment_code.'-c'), 'POST', $path.'/capture', allowDecline: true);
            if ($remote === []) {
                $payment->update(['status' => 'FAILED']);
                return;
            }
            abort_unless(($remote['id'] ?? null) === $payment->transaction_ref, 409, 'Giao dịch PayPal Sandbox không khớp với hóa đơn.');
        }

        $receipt = data_get($remote, 'purchase_units.0.payments.captures.0', []);
        $status = $receipt['status'] ?? null;
        if ($status === 'COMPLETED') {
            abort_unless(!empty($receipt['id']) && data_get($receipt, 'amount.currency_code') === 'USD'
                && data_get($receipt, 'amount.value') === $payment->raw_response['sandbox_amount']
                && Money::minor($invoice->total_amount) === Money::minor($payment->amount),
                409, 'Số tiền PayPal không khớp.');
            if ($invoice->status === 'UNPAID' && Money::minor($invoice->paid_amount) === 0) {
                app(OnlineOrderService::class)->settleInvoice($order, $invoice);
            }
            $payment->update(['status' => 'SUCCESS', 'provider_transaction_id' => $receipt['id'], 'paid_at' => now()]);
            app(OnlineOrderService::class)->event($order, null, 'PAYPAL_PAID');
        } elseif (in_array($status, ['DECLINED', 'DENIED', 'FAILED'], true) || ($remote['status'] ?? null) === 'VOIDED') {
            $payment->update(['status' => 'FAILED']);
        } elseif (($cancel || $payment->expired_at?->isPast())
            && $this->awaitingApproval($remote)) {
            $payment->update(['status' => 'FAILED', 'response_code' => $cancel ? 'cancelled' : 'expired']);
        }
    }

    public function refund(Payment $payment): void
    {
        $path = '/v2/payments/captures/'.rawurlencode($payment->provider_transaction_id).'/refund';
        $remote = $this->send($this->client()->withHeader('PayPal-Request-Id', $payment->payment_code.'-r'), 'POST', $path);
        abort_unless(($remote['status'] ?? null) === 'COMPLETED', 409, 'PayPal Sandbox đang xử lý hoàn tiền.');
    }

    private function assertUnpaid(Order $order, object $invoice): void
    {
        abort_unless($order->status === 'PENDING' && $order->payment_method === 'PREPAID'
            && $invoice->status === 'UNPAID' && Money::minor($invoice->paid_amount) === 0,
            409, 'Đơn không đủ điều kiện thanh toán PayPal Sandbox.');
    }

    private function getOrder(PendingRequest $client, Payment $payment): array
    {
        $remote = $this->send($client, 'GET', '/v2/checkout/orders/'.rawurlencode($payment->transaction_ref));
        abort_unless(($remote['id'] ?? null) === $payment->transaction_ref
            && data_get($remote, 'purchase_units.0.custom_id') === $payment->payment_code
            && data_get($remote, 'purchase_units.0.amount.currency_code') === 'USD'
            && data_get($remote, 'purchase_units.0.amount.value') === $payment->raw_response['sandbox_amount'],
            409, 'Giao dịch PayPal không khớp với hóa đơn.');

        return $remote;
    }

    private function awaitingApproval(array $remote): bool
    {
        return in_array($remote['status'] ?? null, ['CREATED', 'SAVED', 'PAYER_ACTION_REQUIRED'], true);
    }

    private function client(): PendingRequest
    {
        abort_unless($this->configured(), 503, 'PayPal Sandbox chưa được cấu hình.');
        $token = $this->send(Http::asForm()->withBasicAuth(config('paypal.client_id'), config('paypal.client_secret')),
            'POST', '/v1/oauth2/token', ['grant_type' => 'client_credentials'])['access_token'] ?? null;
        abort_unless(is_string($token) && $token !== '', 502, 'PayPal Sandbox chưa cấp phiên thanh toán.');

        return Http::withToken($token)->withHeader('Prefer', 'return=representation');
    }

    private function send(PendingRequest $client, string $method, string $path, array $data = [], bool $allowDecline = false): array
    {
        $client->baseUrl(self::SANDBOX_API)->acceptJson()->connectTimeout(4)->timeout(10)->withoutRedirecting();
        if (!ini_get('curl.cainfo') && !ini_get('openssl.cafile')) {
            $bundle = storage_path('app/cacert.pem');
            if (is_readable($bundle)) {
                $client->withOptions(['verify' => $bundle]);
            } elseif (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
                $client->withOptions(['curl' => [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA]]);
            }
        }

        try {
            $response = $method === 'GET' ? $client->get($path) : $client->post($path, $data ?: new \stdClass());
        } catch (ConnectionException $error) {
            if (str_contains($error->getMessage(), 'cURL error 60:')) {
                abort(502, 'Máy chủ chưa xác minh được chứng chỉ của PayPal Sandbox. Vui lòng liên hệ quản trị viên.');
            }
            abort(502, 'Chưa kết nối được với PayPal Sandbox. Vui lòng thử lại.');
        }
        if ($path === '/v1/oauth2/token' && $response->json('error') === 'invalid_client') {
            abort(503, 'PayPal từ chối thông tin ứng dụng. Hãy kiểm tra Client ID và Client Secret trong mục Sandbox.');
        }
        if ($allowDecline && $response->status() === 422
            && in_array($response->json('details.0.issue'), ['INSTRUMENT_DECLINED', 'PAYER_CANNOT_PAY'], true)) {
            return [];
        }
        abort_unless($response->successful() && is_array($response->json()), 502,
            'PayPal chưa xác nhận giao dịch. Vui lòng thử lại.');

        return $response->json();
    }
}
