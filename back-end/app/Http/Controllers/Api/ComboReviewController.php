<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{ComboReview, MenuItemSuggestion, Order};
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ComboReviewController extends Controller
{
    public function index(Request $request, int $id): JsonResponse
    {
        MenuItemSuggestion::findOrFail($id);
        $page = ComboReview::with('user')->where('suggestion_id', $id)
            ->orderByDesc('id')->paginate(max(1, min((int) $request->query('per_page', 10), 20)));
        $ratings = ComboReview::where('suggestion_id', $id)->selectRaw('rating, COUNT(*) as count')
            ->groupBy('rating')->pluck('count', 'rating');
        $count = (int) $ratings->sum();
        $average = $count ? round($ratings->reduce(fn ($sum, $n, $rating) => $sum + (int) $rating * (int) $n, 0) / $count, 1) : 0;

        return response()->json(['data' => [
            'items' => $page->getCollection()->map(fn (ComboReview $review) => $this->format($review))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'summary' => ['count' => $count, 'average' => $average,
                'breakdown' => collect(range(1, 5))->mapWithKeys(fn ($rating) => [$rating => (int) ($ratings[$rating] ?? 0)]),
            ],
        ]]);
    }

    public function eligibility(Request $request, int $id): JsonResponse
    {
        MenuItemSuggestion::findOrFail($id);
        $existing = ComboReview::where('suggestion_id', $id)->where('user_id', $request->user()->id)->first();
        return response()->json(['data' => [
            'can_review' => $this->eligibleOrderId($request, $id) !== null,
            'existing_review' => $existing ? $this->format($existing) : null,
        ]]);
    }

    public function save(Request $request, int $id): JsonResponse
    {
        MenuItemSuggestion::findOrFail($id);
        $data = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);
        $orderId = $this->eligibleOrderId($request, $id);
        if ($orderId === null) {
            throw ValidationException::withMessages(['suggestion_id' => 'Bạn cần hoàn thành đơn có combo này trước khi đánh giá.']);
        }
        $review = ComboReview::updateOrCreate(
            ['suggestion_id' => $id, 'user_id' => $request->user()->id],
            ['order_id' => $orderId, 'rating' => $data['rating'], 'comment' => trim($data['comment'] ?? '') ?: null],
        );
        return response()->json(['data' => $this->format($review->load('user'))]);
    }

    private function eligibleOrderId(Request $request, int $id): ?int
    {
        return Order::query()->where('customer_id', $request->user()->id)
            ->where('status', 'COMPLETED')
            ->whereExists(fn ($query) => $query->select(DB::raw(1))->from('order_combo_discounts')
                ->whereColumn('order_combo_discounts.order_id', 'orders.id')->where('suggestion_id', $id))
            ->orderByDesc('completed_at')->value('id');
    }

    private function format(ComboReview $review): array
    {
        return [
            'id' => (int) $review->id,
            'rating' => (int) $review->rating,
            'comment' => $review->comment,
            'created_at' => $review->created_at?->toIso8601String(),
            'user' => ['name' => $review->user?->name ?? 'Khách hàng'],
        ];
    }
}
