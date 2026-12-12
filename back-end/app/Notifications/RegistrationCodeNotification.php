<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class RegistrationCodeNotification extends Notification
{
    public function __construct(public readonly string $code) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Mã xác thực đăng ký K-SPICY')
            ->greeting('Xin chào!')
            ->line('Mã xác thực email của bạn là '.$this->code)
            ->line('Mã có hiệu lực trong 10 phút và chỉ dùng được một lần.')
            ->line('Nếu bạn không yêu cầu đăng ký, hãy bỏ qua email này.');
    }
}
