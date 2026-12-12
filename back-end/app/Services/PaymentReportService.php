<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Đối soát giao dịch: thống kê payments SUCCESS theo phương thức và khoảng thời gian.
 *
 * Giờ nhận vào là giờ Việt Nam; đổi sang múi giờ lưu trữ của ứng dụng để so khớp.
 */
class PaymentReportService
{
    public const METHODS = ['CASH', 'BANK_TRANSFER', 'QR', 'ONLINE_GATEWAY', 'OTHER'];

    public function summary(string $from, string $to, array $methods = [], ?int $collectorId = null, ?string $orderType = null, int $perPage = 50): array
    {
        $fromAt = Carbon::parse($from, 'Asia/Ho_Chi_Minh')->setTimezone(config('app.timezone'));
        $toAt = Carbon::parse($to, 'Asia/Ho_Chi_Minh')->setTimezone(config('app.timezone'));

        $query = DB::table('payments as p')
            ->join('invoices as i', 'i.id', '=', 'p.invoice_id')
            ->join('orders as o', 'o.id', '=', 'i.order_id')
            ->leftJoin('users as u', 'u.id', '=', 'p.processed_by')
            ->where('p.status', 'SUCCESS')
            ->where('p.processed_at', '>=', $fromAt)
            ->where('p.processed_at', '<', $toAt);

        if ($methods) {
            $query->whereIn('p.method', $methods);
        }
        if ($collectorId) {
            $query->where('p.processed_by', $collectorId);
        }
        if ($orderType) {
            $query->where('o.order_type', $orderType);
        }

        $base = $query;

        $rows = (clone $base)->orderBy('p.processed_at')->orderBy('p.id')
            ->get(['p.id', 'p.invoice_id', 'p.method', 'p.amount', 'p.processed_by', 'p.processed_at', 'p.transaction_ref',
                'i.code as invoice_code', 'o.code as order_code', 'o.order_type', 'u.name as collector']);

        $cents = fn ($amount) => (int) round((float) $amount * 100);

        $byMethod = collect(self::METHODS)->map(function ($method) use ($rows, $cents) {
            $items = $rows->where('method', $method);
            return [
                'code' => $method,
                'label' => $this->label($method),
                'amount' => $items->sum(fn ($p) => $cents($p->amount)) / 100,
                'payment_count' => $items->count(),
                'invoice_count' => $items->pluck('invoice_id')->unique()->count(),
            ];
        })->values()->all();

        $byDay = $rows->groupBy(fn ($p) => Carbon::parse($p->processed_at, config('app.timezone'))
                ->setTimezone('Asia/Ho_Chi_Minh')->toDateString())
            ->map(function ($items, $date) use ($cents) {
                $methods = [];
                foreach (self::METHODS as $method) {
                    $methods[$method] = $items->where('method', $method)->sum(fn ($p) => $cents($p->amount)) / 100;
                }
                return ['date' => $date, 'total' => $items->sum(fn ($p) => $cents($p->amount)) / 100, 'methods' => $methods];
            })->sortKeys()->values()->all();

        $refunded = DB::table('payments as p')
            ->where('p.status', 'REFUNDED')
            ->where('p.processed_at', '>=', $fromAt)
            ->where('p.processed_at', '<', $toAt)
            ->get(['p.amount']);

        $detailQuery = (clone $base)->select(['p.id', 'p.invoice_id', 'p.method', 'p.amount', 'p.processed_at', 'p.transaction_ref',
                'i.code as invoice_code', 'o.code as order_code', 'o.order_type', 'u.name as collector'])
            ->orderByDesc('p.processed_at')->orderByDesc('p.id');

        $paginated = $detailQuery->paginate($perPage);

        return [
            'from' => $fromAt->toIso8601String(),
            'to' => $toAt->toIso8601String(),
            'totals' => [
                'amount' => $rows->sum(fn ($p) => $cents($p->amount)) / 100,
                'payment_count' => $rows->count(),
                'invoice_count' => $rows->pluck('invoice_id')->unique()->count(),
            ],
            'by_method' => $byMethod,
            'by_day' => $byDay,
            'refunded' => [
                'amount' => $refunded->sum(fn ($p) => $cents($p->amount)) / 100,
                'payment_count' => $refunded->count(),
            ],
            'payments' => $paginated->getCollection()->map(fn ($p) => [
                'id' => (int) $p->id,
                'invoice_code' => $p->invoice_code,
                'order_code' => $p->order_code,
                'order_type' => $p->order_type,
                'method' => $p->method,
                'amount' => $cents($p->amount) / 100,
                'collector' => $p->collector,
                'transaction_ref' => $p->transaction_ref,
                'processed_at' => Carbon::parse($p->processed_at)->toIso8601String(),
            ])->values()->all(),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
        ];
    }

    public function label(string $method): string
    {
        return [
            'CASH' => 'Tiền mặt',
            'BANK_TRANSFER' => 'Chuyển khoản',
            'QR' => 'QR',
            'ONLINE_GATEWAY' => 'Cổng thanh toán',
            'OTHER' => 'Khác',
        ][$method] ?? $method;
    }
}
