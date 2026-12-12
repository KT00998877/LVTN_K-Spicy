<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{Campaign, Promotion, Voucher};
use App\Services\VoucherService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PublicCampaignController — API cho khách (Phase 5).
 *
 * Endpoint:
 *  - GET /api/campaigns?active=1                — danh sách campaign đang chạy
 *  - GET /api/campaigns/{slug}                  — chi tiết campaign + voucher + promotion con
 *
 * Khác biệt với ManagerCampaignController:
 *  - CHỈ trả campaign is_live (active + trong window).
 *  - Không có audit, không có toggle.
 *  - Ẩn các promotion đã tắt / hết quota.
 */
class PublicCampaignController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Campaign::query()
            ->live()
            ->with(['voucher', 'promotions' => fn ($query) => $query->where('is_active', true)])
            ->orderByDesc('starts_at')
            ->orderByDesc('id');

        // optional: lọc theo is_active chính xác (mặc định chỉ lấy active+trong window)
        if ($request->has('active')) {
            $query->where('is_active', $request->boolean('active'));
        }
        if ($request->boolean('without_voucher')) $query->whereNull('voucher_id');

        $perPage = min(50, max(5, (int) $request->query('per_page', 12)));
        $page = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data'    => collect($page->items())->map(fn (Campaign $c) => $this->formatSummary($c))->values(),
            'meta'    => [
                'total'        => $page->total(),
                'per_page'     => $page->perPage(),
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
            ],
        ]);
    }

    public function show(string $slug): JsonResponse
    {
        $campaign = Campaign::live()
            ->where('slug', $slug)
            ->with(['voucher', 'promotions' => function ($q) {
                $q->where('is_active', true)->orderByDesc('priority')->orderByDesc('id');
            }])
            ->firstOrFail();

        return response()->json([
            'success' => true,
            'data'    => $this->formatDetail($campaign, collect([$campaign->voucher])->filter($this->voucherAvailable(...))),
        ]);
    }

    public function vouchers(): JsonResponse
    {
        $campaigns = Campaign::live()->with(['voucher', 'promotions' => fn ($query) => $query->where('is_active', true)])->orderByDesc('id')->get();
        $vouchers = $campaigns->filter(fn (Campaign $campaign) => $this->voucherAvailable($campaign->voucher))
            ->unique('voucher_id')->map(function (Campaign $campaign) {
                $summary = $this->formatSummary($campaign);
                return [
                    ...$this->formatVoucher($campaign->voucher),
                    'campaign_slug' => $campaign->slug,
                    'campaign_name' => $campaign->name,
                    'cover_image_url' => $campaign->cover_image_url,
                    'starts_at' => $summary['starts_at'],
                    'ends_at' => $summary['ends_at'],
                    'application_hours' => $summary['application_hours'],
                ];
            })->values();

        return response()->json(['success' => true, 'data' => $vouchers]);
    }

    public function combos(\App\Services\MenuSuggestionService $suggestions): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $suggestions->featuredCombos(PHP_INT_MAX)]);
    }

    public function saveVoucher(Request $request, string $slug, VoucherService $wallet): JsonResponse
    {
        $data = $request->validate(['voucher_id' => ['required', 'integer', 'min:1']]);
        $user = $request->user();
        abort_unless($user->is_active && $user->roles()->where('code', 'CUSTOMER')->exists(), 403);

        DB::transaction(function () use ($user, $slug, $data, $wallet): void {
            $campaign = Campaign::live()->where('slug', $slug)->lockForUpdate()->firstOrFail();
            $voucher = $campaign->voucher()->lockForUpdate()->first();
            if (!$this->voucherAvailable($voucher) || (int) $voucher->id !== (int) $data['voucher_id']) {
                throw ValidationException::withMessages(['voucher_id' => 'Mã của chương trình đã thay đổi hoặc hết hiệu lực.']);
            }
            $wallet->saveFor($user, $voucher);
        }, 3);

        return response()->json(['success' => true, 'message' => 'Đã lưu mã vào tài khoản của bạn.']);
    }

    private function voucherAvailable(?Voucher $voucher): bool
    {
        return $voucher && $voucher->is_active && $voucher->isWithinWindow() && $voucher->hasGlobalQuota();
    }

    /* ============================================================ */
    /* private                                                       */
    /* ============================================================ */

    private function formatSummary(Campaign $c): array
    {
        $startsAt = collect([$c->starts_at, $c->voucher?->starts_at])->filter()->max();
        $endsAt = collect([$c->ends_at, $c->voucher?->ends_at])->filter()->min();
        return [
            'id'              => (int) $c->id,
            'slug'            => $c->slug,
            'name'            => $c->name,
            'cover_image_url' => $c->cover_image_url,
            'description'     => $c->description,
            'starts_at'       => $startsAt?->toIso8601String(),
            'ends_at'         => $endsAt?->toIso8601String(),
            'application_hours' => $c->promotions->filter(fn (Promotion $promotion) => $promotion->is_active && $promotion->isWithinWindow() && $promotion->hasGlobalQuota())
                ->map(function (Promotion $promotion) {
                    $conditions = $promotion->conditions ?? [];
                    $hours = ($conditions['time_from'] ?? '00:00').' – '.($conditions['time_to'] ?? '23:59');
                    $days = collect($conditions['days_of_week'] ?? [])->map(fn ($day) => (int) $day === 0 ? 'CN' : 'Thứ '.((int) $day + 1))->implode(', ');
                    return $promotion->name.': '.$hours.($days ? ' ('.$days.')' : '');
                })->values(),
        ];
    }

    private function formatDetail(Campaign $c, $vouchers): array
    {
        $promotions = $c->promotions->filter(fn (Promotion $p) => $p->isWithinWindow() && $p->hasGlobalQuota())
            ->map(fn (Promotion $p) => [
                'id'         => (int) $p->id,
                'slug'       => $p->slug,
                'name'       => $p->name,
                'description'=> $p->description,
                'kind'       => $p->kind?->value,
                'kind_label' => $p->kind?->label(),
                'badge'      => $this->badgeFromConfig($p),
                'config'     => $p->config,
                'conditions' => $p->conditions,
                'ends_at'    => $p->ends_at?->toIso8601String(),
            ])->values();

        return [
            ...$this->formatSummary($c),

            'promotions'      => $promotions,
            'vouchers'        => $vouchers->map($this->formatVoucher(...))->values(),
        ];
    }

    private function formatVoucher(Voucher $v): array
    {
        return [
            'id'                 => (int) $v->id,
            'code'               => $v->code,
            'name'               => $v->name,
            'description'        => $v->description,
            'starts_at'          => $v->starts_at?->toIso8601String(),
            'usage_limit_per_user' => $v->usage_limit_per_user,
            'type'               => $v->type,
            'value'              => (float) $v->value,
            'min_order_subtotal' => (float) $v->min_order_subtotal,
            'ends_at'            => $v->ends_at?->toIso8601String(),
            'badge'              => $v->type === 'PERCENT'
                ? '-'.rtrim(rtrim(number_format((float) $v->value, 1), '0'), '.').'%'
                : '-'.number_format((float) $v->value).'đ',
            'max_discount'       => $v->max_discount_amount !== null ? (float) $v->max_discount_amount : null,
        ];
    }

    private function badgeFromConfig(Promotion $p): string
    {
        $cfg = $p->config ?? [];
        return match ($p->kind?->value) {
            'PERCENT_OFF' => '-'.rtrim(rtrim(number_format((float) ($cfg['value'] ?? 0), 1), '0'), '.').'%',
            'FIXED_OFF'   => '-'.number_format((float) ($cfg['value'] ?? 0)).'đ',
            'BXGY'        => 'Mua '.(int) ($cfg['buy_qty'] ?? 0).' tặng '.(int) ($cfg['get_qty'] ?? 0),
            'COMBO'       => 'Combo '.number_format((float) ($cfg['bundle_price'] ?? 0)).'đ',
            default       => '',
        };
    }
}
