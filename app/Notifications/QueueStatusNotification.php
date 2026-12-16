<?php

namespace App\Notifications;

use App\Models\Queue;
use App\Notifications\Channels\FcmChannel;
use Illuminate\Notifications\Notification;

/**
 * Tells a patient about their queue: almost their turn, called, or skipped.
 * Stored for the in-app list and pushed to their phone when FCM is set up.
 */
class QueueStatusNotification extends Notification
{
    public const NEAR = "queue_near";
    public const CALLED = "queue_called";
    public const SKIPPED = "queue_skipped";

    public function __construct(
        public Queue $queue,
        public string $type,
        public int $ahead = 0,
    ) {}

    public function via(object $notifiable): array
    {
        return ["database", FcmChannel::class];
    }

    public function toArray(object $notifiable): array
    {
        [$title, $message] = $this->content();

        return [
            "type" => $this->type,
            "title" => $title,
            "message" => $message,
            "queue_id" => $this->queue->id,
            "queue_code" => $this->queue->queue_code,
            "department_name" => $this->queue->department?->name,
        ];
    }

    public function toFcm(object $notifiable): array
    {
        [$title, $message] = $this->content();

        return [
            "title" => $title,
            "body" => $message,
            "data" => [
                "type" => $this->type,
                "queue_id" => $this->queue->id,
            ],
        ];
    }

    /** @return array{0: string, 1: string} */
    private function content(): array
    {
        $code = $this->queue->queue_code;
        $poli = $this->queue->department?->name ?? "poli";

        return match ($this->type) {
            self::CALLED => [
                "Giliran Anda!",
                "Antrian {$code} dipanggil. Silakan menuju {$poli}" .
                    ($this->queue->counter_number ? " (loket {$this->queue->counter_number})" : "") .
                    ".",
            ],
            self::SKIPPED => [
                "Antrian Anda dilewati",
                "Antrian {$code} di {$poli} dilewati karena Anda belum hadir saat dipanggil. Silakan lapor ke petugas.",
            ],
            default => [
                "Sebentar lagi giliran Anda",
                $this->ahead > 0
                    ? "Antrian {$code} di {$poli}: tinggal {$this->ahead} antrian lagi sebelum Anda. Mohon bersiap di ruang tunggu."
                    : "Antrian {$code} di {$poli}: Anda antrian berikutnya. Mohon bersiap di ruang tunggu.",
            ],
        };
    }
}
