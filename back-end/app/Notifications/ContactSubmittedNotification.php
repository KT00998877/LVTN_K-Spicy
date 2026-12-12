<?php

namespace App\Notifications;

use App\Models\ContactMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

/**
 * Gửi lời nhắn mới của khách tới hộp thư của nhà hàng (CONTACT_EMAIL).
 * Ảnh đính kèm được đọc lại từ disk public khi dựng email.
 */
class ContactSubmittedNotification extends Notification
{
    public function __construct(private readonly ContactMessage $contact) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $topics = ['FEEDBACK' => 'Góp ý dịch vụ', 'FRANCHISE' => 'Hợp tác / nhượng quyền', 'OTHER' => 'Khác'];
        $mail = (new MailMessage)
            ->subject('Lời nhắn mới từ '.$this->contact->name.' · '.($topics[$this->contact->topic] ?? $this->contact->topic))
            ->greeting('Lời nhắn mới từ khách hàng')
            ->line('Tên: '.$this->contact->name)
            ->line('Email: '.$this->contact->email)
            ->when($this->contact->phone, fn (MailMessage $m) => $m->line('Điện thoại: '.$this->contact->phone))
            ->when($this->contact->address, fn (MailMessage $m) => $m->line('Địa chỉ: '.$this->contact->address))
            ->line('Chủ đề: '.($topics[$this->contact->topic] ?? $this->contact->topic))
            ->line('Nội dung:')
            ->line($this->contact->message)
            ->action('Mở hộp thư liên hệ', rtrim((string) config('app.frontend_url'), '/').'/staff/manager/contacts')
            ->salutation(config('app.restaurant_name'));

        foreach ($this->contact->images ?? [] as $path) {
            $disk = Storage::disk('public');
            if ($disk->exists($path)) {
                $mail->attachData($disk->get($path), basename($path), ['mime' => $disk->mimeType($path)]);
            }
        }

        return $mail;
    }
}
