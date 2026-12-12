<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PaymentReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Đối soát giao dịch thanh toán (thu ngân / quản lý).
 */
class PaymentReportController extends Controller
{
    public function __construct(private readonly PaymentReportService $service)
    {
    }

    /** GET /api/staff/payments/summary?from=&to=&methods[]=&collector_id=&order_type=&page= */
    public function summary(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d\TH:i'],
            'to' => ['required', 'date_format:Y-m-d\TH:i', 'after:from'],
            'methods' => ['sometimes', 'array'],
            'methods.*' => ['string', 'in:CASH,BANK_TRANSFER,QR,ONLINE_GATEWAY,OTHER'],
            'collector_id' => ['sometimes', 'integer', 'exists:users,id'],
            'order_type' => ['sometimes', 'string', 'in:DINE_IN,TAKEAWAY,ONLINE,COUNTER'],
            'per_page' => ['sometimes', 'integer', 'min:10', 'max:200'],
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->service->summary(
                $data['from'],
                $data['to'],
                $data['methods'] ?? [],
                isset($data['collector_id']) ? (int) $data['collector_id'] : null,
                $data['order_type'] ?? null,
                (int) ($data['per_page'] ?? 50),
            ),
        ]);
    }
}
