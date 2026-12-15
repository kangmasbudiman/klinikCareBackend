<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PasswordResetCodeNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $code,
        private readonly int $expiresInMinutes,
    ) {}

    public function via(object $notifiable): array
    {
        return ["mail"];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage())
            ->subject("Kode reset password Anda")
            ->greeting("Halo, {$notifiable->name}")
            ->line("Kami menerima permintaan untuk mengatur ulang password akun Anda.")
            ->line("Kode reset password Anda:")
            ->line("**{$this->code}**")
            ->line("Kode berlaku {$this->expiresInMinutes} menit. Jangan berikan kode ini kepada siapa pun, termasuk petugas klinik.")
            ->line("Jika Anda tidak meminta reset password, abaikan email ini. Password Anda tidak berubah.");
    }
}
