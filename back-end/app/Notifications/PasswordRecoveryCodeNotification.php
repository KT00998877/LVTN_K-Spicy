<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PasswordRecoveryCodeNotification extends Notification
{
    public function __construct(public readonly string $code) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Mã khôi phục mật khẩu K-SPICY')
            ->greeting('Xin chào!')
            ->line('Mã khôi phục mật khẩu của bạn là '.$this->code)
            ->line('Nhập mã này tại màn hình đặt lại mật khẩu. Mã chỉ dùng được một lần và có hiệu lực trong '.config('auth.passwords.users.expire', 60).' phút.')
            ->action('Đặt mật khẩu mới', rtrim(config('app.frontend_url'), '/').'/dat-lai-mat-khau?email='.urlencode($notifiable->email))
            ->line('Nếu bạn không yêu cầu, hãy bỏ qua email này.');
    }
}
