<?php

namespace App\Notifications;

use App\Models\MedicalResumeShare;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Email ke pasien berisi tautan resume medis (tanpa isi medis). */
class MedicalResumeLink extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public array $backoff = [60, 300];

    public function __construct(
        private readonly string $patientName,
        private readonly string $clinicName,
        private readonly string $url,
    ) {}

    public function via(object $notifiable): array
    {
        return ["mail"];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage())
            ->subject("Resume medis dari {$this->clinicName}")
            ->greeting("Halo, {$this->patientName}")
            ->line("Resume medis Anda dari {$this->clinicName} sudah tersedia.")
            ->line("Masukkan tanggal lahir pasien untuk membukanya. Tautan berlaku " . MedicalResumeShare::VALID_DAYS . " hari.")
            ->action("Buka resume medis", $this->url)
            ->line("Jangan teruskan email ini. Abaikan bila Anda merasa tidak pernah berobat di klinik tersebut.");
    }
}
