<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Dikirim lewat antrean: halaman "lupa password" langsung merespons walau
 * server SMTP lambat, dan pengiriman dicoba ulang bila SMTP sedang gagal.
 */
class PasswordResetCodeNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Kode berlaku 15 menit — tidak ada gunanya mencoba lebih lama dari itu. */
    public int $tries = 3;
    public array $backoff = [30, 120];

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
            ->subject("Kode reset password Clinexa")
            ->greeting("Halo, {$notifiable->name}")
            ->line("Kami menerima permintaan untuk mengatur ulang password akun Anda.")
            ->line("Kode reset password Anda:")
            ->line("**{$this->code}**")
            ->line("Kode berlaku {$this->expiresInMinutes} menit. Jangan berikan kode ini kepada siapa pun, termasuk petugas klinik.")
            ->line("Jika Anda tidak meminta reset password, abaikan email ini. Password Anda tidak berubah.");
    }
}
