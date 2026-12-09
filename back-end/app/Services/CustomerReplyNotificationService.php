<?php

namespace App\Services;

use App\Events\CustomerOrderNotificationCreated;
use App\Models\{ContactMessage, Review, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CustomerReplyNotificationService
{
    public function contactReplied(ContactMessage $contact): void
    {
        $this->send($contact->customer_id, (int) $contact->id, [
            'event' => 'CONTACT_REPLIED',
            'name' => 'Nhà hàng đã phản hồi liên hệ',
            'message' => 'Bạn có phản hồi mới cho lời nhắn đã gửi.',
            'cta_text' => 'Xem phản hồi',
            'url' => '/lien-he?tin='.$contact->id,
        ]);
    }

    public function reviewReplied(Review $review): void
    {
        $this->send($review->user_id, (int) $review->id, [
            'event' => 'FOOD_REVIEW_REPLIED',
            'name' => 'Nhà hàng đã phản hồi đánh giá món',
            'message' => 'Bạn có phản hồi mới cho đánh giá món ăn đã gửi.',
            'cta_text' => 'Xem đánh giá',
            'url' => '/tai-khoan?tab=reviews&review='.$review->id,
        ]);
    }

    private function send(int $customerId, int $subjectId, array $data): void
    {
        $id = (string) Str::uuid();
        $createdAt = now();
        DB::table('notifications')->insert([
            'id' => $id,
            'type' => 'customer.reply',
            'notifiable_type' => User::class,
            'notifiable_id' => $customerId,
            'data' => json_encode($data, JSON_THROW_ON_ERROR),
            'deduplication_key' => $data['event'].':'.$subjectId,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        CustomerOrderNotificationCreated::dispatch($customerId, [
            'id' => $id,
            'data' => $data,
            'read_at' => null,
            'created_at' => $createdAt->toIso8601String(),
        ]);
    }
}
