<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CounterOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Đơn tại quầy + tra cứu khách hàng theo số điện thoại (thu ngân).
 */
class CounterOrderController extends Controller
{
    public function __construct(private readonly CounterOrderService $service)
    {
    }

    /** GET /api/staff/customers/lookup?phone= */
    public function lookupCustomer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
        ]);

        $customer = $this->service->lookupCustomer($data['phone']);

        return response()->json([
            'success' => true,
            'data' => $customer,
        ]);
    }

    /** POST /api/staff/counter-orders */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_request_id' => ['nullable', 'string', 'max:64'],
            'phone' => ['nullable', 'string', 'max:20'],
            'note' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.menu_item_id' => ['required', 'integer', 'exists:menu_items,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'items.*.spicy_level' => ['sometimes', 'integer', 'min:0', 'max:7'],
            'items.*.note' => ['nullable', 'string', 'max:200'],
            'items.*.topping_ids' => ['sometimes', 'array'],
            'items.*.topping_ids.*' => ['integer', 'exists:menu_items,id'],
        ]);

        /** @var \App\Models\User $user */
        $user = $request->user();
        $result = $this->service->create($data, $user);

        return response()->json(['success' => true, 'data' => $result], 201);
    }
}
