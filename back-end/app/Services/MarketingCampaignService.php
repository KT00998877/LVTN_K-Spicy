<?php

namespace App\Services;

use App\Events\CustomerPromoNotificationCreated;
use App\Models\MarketingCampaign;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * MarketingCampaignService — gửi ưu đãi theo thời điểm hẹn tới khách thân thiết.
 *
 * Quy tắc BR-MKT-*:
 *  - BR-MKT-01: chỉ campaign SCHEDULED mới được gửi; SENT/SKIPPED/CANCELLED là kết thúc.
 *  - BR-MKT-02: ưu đãi có mã voucher bắt buộc.
 *  - BR-MKT-03: chỉ gửi khi voucher còn hiệu lực và còn lượt sử dụng.
 *  - BR-MKT-05: chỉ nhắm khách đã từng chi (khách thân thiết), trừ khi campaign
 *    nhắm tất cả (target_tier_ids rỗng) thì vẫn giới hạn khách đã đăng ký.
 */
class MarketingCampaignService
{
    /** Loại notification lưu trong bảng `notifications`. */
    public const NOTIFICATION_TYPE = 'customer.promo';

    /**
     * Tìm các campaign đã tới thời điểm gửi.
     *
     * @return \Illuminate\Support\Collection<int, MarketingCampaign>
     */
    public function dueCampaigns()
    {
        return MarketingCampaign::scheduled()
            ->where('send_at', '<=', now())
            ->get();
    }

    /**
     * Gửi 1 campaign cho nhóm khách mục tiêu.
     *
     * @return int số khách thực sự nhận được
     */
    public function send(MarketingCampaign $campaign, bool $skipInvalidVoucher = false): int
    {
        abort_if(! $campaign->isScheduled(), 422, 'Chiến dịch không ở trạng thái chờ gửi.');
        abort_if($campaign->voucher_code === null || $campaign->voucher_code === '', 422, 'Chiến dịch chưa có mã voucher.');

        $voucher = $campaign->voucher()->first();
        if (! $voucher || ! $voucher->is_active || ! $voucher->isWithinWindow() || ! $voucher->hasGlobalQuota()) {
            if ($skipInvalidVoucher) {
                $campaign->forceFill(['status' => MarketingCampaign::STATUS_SKIPPED])->save();
            }
            abort(422, $skipInvalidVoucher
                ? 'Voucher đã hết hạn, bị tắt hoặc hết lượt sử dụng. Chiến dịch được đánh dấu bỏ qua.'
                : 'Voucher chưa có hiệu lực, đã hết hạn, bị tắt hoặc hết lượt sử dụng.');
        }

        $recipients = $this->recipients($campaign);
        $sent = 0;

        foreach ($recipients as $user) {
            if ($this->notifyUser($campaign, $user)) $sent++;
        }

        $campaign->forceFill([
            'status'        => MarketingCampaign::STATUS_SENT,
            'sent_at'       => now(),
            'recipient_count' => $sent,
        ])->save();

        return $sent;
    }

    /**
     * Gửi 1 campaign cho nhóm khách mục tiêu.
     *
     * @return int số khách thực sự nhận được
     */
    public function recipients(MarketingCampaign $campaign)
    {
        $tierIds = $campaign->target_tier_ids ?: [];

        $query = User::query()
            ->where('is_active', true)
            ->whereNotNull('email');

        if ($tierIds !== []) {
            // Nhắm hạng cụ thể: chỉ khách thuộc các hạng đó.
            $query->whereIn('loyalty_tier_id', $tierIds);
        }

        // Khách thân thiết = đã từng chi. Ngoại lệ: campaign nhắm đúng hạng thì
        // vẫn giữ điều kiện này vì khách mới chưa có hạng thuộc đúng danh sách.
        if ($tierIds === []) {
            $query->where('total_spent', '>', 0);
        }

        return $query->orderByDesc('total_spent')->get();
    }

    public function sendVoucher(int $voucherId, ?int $customerId, ?string $note = null): int
    {
        return DB::transaction(function () use ($voucherId, $customerId, $note): int {
            $voucher = Voucher::query()->lockForUpdate()->findOrFail($voucherId);
            if (!$voucher->is_active || !$voucher->isWithinWindow() || !$voucher->hasGlobalQuota()) {
                throw ValidationException::withMessages(['voucher' => 'Chỉ gửi được mã đang có hiệu lực và còn lượt sử dụng.']);
            }

            $customers = User::query()->where('is_active', true)
                ->whereHas('roles', fn ($roles) => $roles->where('code', 'CUSTOMER'));
            if ($customerId !== null) {
                $customers->whereKey($customerId);
                if (!$customers->exists()) {
                    throw ValidationException::withMessages(['customer_id' => 'Khách đã chọn không còn hoạt động.']);
                }
            }

            $wallet = app(VoucherService::class);
            $description = trim($voucher->description ?? '') ?: 'Bạn vừa nhận được mã giảm giá từ K-SPICY.';
            $note = trim($note ?? '');
            $message = $note === '' ? $description : $note."\n\n".$description;
            $sent = 0;
            foreach ($customers->lazyById(200) as $customer) {
                $wallet->saveFor($customer, $voucher);
                $sent += (int) $this->notify($customer, [
                    'event' => 'PROMO_CAMPAIGN',
                    'name' => $voucher->name,
                    'message' => $message,
                    'voucher_code' => $voucher->code,
                    'cta_text' => 'Dùng mã',
                ], 'voucher:'.$voucher->id.':'.$customer->id);
            }
            return $sent;
        }, 3);
    }

    /**
     * Ghi thông báo một lần cho mỗi cặp chiến dịch và khách.
     */
    public function notifyUser(MarketingCampaign $campaign, User $user): bool
    {
        return $this->notify($user, [
            'event'        => 'PROMO_CAMPAIGN',
            'campaign_id'  => $campaign->id,
            'name'         => $campaign->name,
            'message'      => $campaign->message,
            'voucher_code' => $campaign->voucher_code,
            'banner_image_url' => $campaign->banner_image_url,
            'accent_color' => $campaign->accent_color,
            'cta_text'     => $campaign->cta_text,
            'landing_url'  => $campaign->landing_url,
        ], 'promo:'.$campaign->id.':'.$user->id);
    }

    private function notify(User $user, array $data, string $deduplicationKey): bool
    {
        $id = (string) Str::uuid();
        $createdAt = now();
        $inserted = DB::table('notifications')->insertOrIgnore([
            'id' => $id,
            'type' => self::NOTIFICATION_TYPE,
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => json_encode($data, JSON_THROW_ON_ERROR),
            'deduplication_key' => $deduplicationKey,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        if (! $inserted) return false;

        CustomerPromoNotificationCreated::dispatch((int) $user->id, [
            'id' => $id,
            'data' => $data,
            'read_at' => null,
            'created_at' => $createdAt->toIso8601String(),
        ]);

        return true;
    }
}
