<?php

namespace App\Services;

use App\Models\ContactMessage;
use App\Notifications\ContactSubmittedNotification;
use Illuminate\Support\Facades\Notification;

/**
 * Chuyển tiếp lời nhắn mới của khách tới email nhà hàng.
 * Chỉ gửi khi mailer thật sự gửi được (giống luồng trả lời liên hệ);
 * mailer "log"/"array" chỉ dùng cho dev nên bỏ qua để không spam.
 */
class ContactInboxService
{
    public function forwarded(ContactMessage $contact): void
    {
        $transport = config('mail.mailers.'.config('mail.default').'.transport');
        if (!in_array($transport, ['smtp', 'sendmail', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun'], true)) {
            return;
        }

        $to = (string) config('app.contact_email');
        if ($to === '') {
            return;
        }

        Notification::route('mail', $to)->notify(new ContactSubmittedNotification($contact));
    }
}
