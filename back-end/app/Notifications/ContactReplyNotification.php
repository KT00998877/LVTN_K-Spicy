<?php

namespace App\Notifications;

use App\Models\ContactMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ContactReplyNotification extends Notification
{
    public function __construct(private readonly ContactMessage $contact) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Phản hồi liên hệ từ '.config('app.restaurant_name'))
            ->greeting('Xin chào '.$this->contact->name.'!')
            ->line('Nhà hàng đã phản hồi lời nhắn của bạn.')
            ->action('Xem phản hồi', rtrim((string) config('app.frontend_url'), '/').$this->contact->trackingPath())
            ->salutation('Trân trọng, '.config('app.restaurant_name'));
    }
}
