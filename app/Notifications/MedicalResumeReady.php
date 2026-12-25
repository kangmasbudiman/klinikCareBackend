<?php

namespace App\Notifications;

use App\Notifications\Channels\FcmChannel;
use Illuminate\Notifications\Notification;

/**
 * Ke aplikasi pasien: resume medis sudah tersedia. Isi medis sengaja tidak
 * disebut, karena notifikasi terlihat di layar kunci.
 */
class MedicalResumeReady extends Notification
{
    public const TYPE = "medical_resume_ready";

    public function __construct(
        private readonly int $resumeId,
        private readonly string $doctorName,
        private readonly bool $updated = false,
    ) {}

    public function via(object $notifiable): array
    {
        return ["database", FcmChannel::class];
    }

    public function toArray(object $notifiable): array
    {
        return [
            "type" => self::TYPE,
            "title" => $this->title(),
            "message" => $this->message(),
            "medical_resume_id" => $this->resumeId,
        ];
    }

    public function toFcm(object $notifiable): array
    {
        return [
            "title" => $this->title(),
            "body" => $this->message(),
            "data" => ["type" => self::TYPE, "medical_resume_id" => $this->resumeId],
        ];
    }

    private function title(): string
    {
        return $this->updated ? "Resume medis diperbarui" : "Resume medis tersedia";
    }

    private function message(): string
    {
        return "Resume medis dari {$this->doctorName} sudah ditandatangani. Buka aplikasi untuk melihat dan mengunduhnya.";
    }
}
