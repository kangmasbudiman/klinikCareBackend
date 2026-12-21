<?php

namespace App\Notifications;

use App\Models\Teleconsultation;
use App\Notifications\Channels\FcmChannel;
use Illuminate\Notifications\Notification;

/**
 * Kabar konsultasi telemedisin untuk pasien: pembayaran dikonfirmasi/ditolak,
 * dokter memulai sesi, pesan baru dari dokter, sesi selesai, dibatalkan.
 * Disimpan untuk daftar notifikasi di aplikasi dan dikirim sebagai push.
 */
class TeleconsultationNotification extends Notification
{
    public const PAYMENT_CONFIRMED = "teleconsult_payment_confirmed";
    public const PAYMENT_REJECTED = "teleconsult_payment_rejected";
    public const STARTED = "teleconsult_started";
    public const NEW_MESSAGE = "teleconsult_message";
    public const COMPLETED = "teleconsult_completed";
    public const CANCELLED = "teleconsult_cancelled";

    public function __construct(
        public Teleconsultation $consultation,
        public string $type,
        public ?string $extra = null,
    ) {}

    public function via(object $notifiable): array
    {
        // Pesan chat cukup push (tidak memenuhi daftar notifikasi)
        return $this->type === self::NEW_MESSAGE ? [FcmChannel::class] : ["database", FcmChannel::class];
    }

    public function toArray(object $notifiable): array
    {
        [$title, $message] = $this->content();

        return [
            "type" => $this->type,
            "title" => $title,
            "message" => $message,
            "teleconsultation_id" => $this->consultation->id,
            "consult_number" => $this->consultation->consult_number,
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
                "teleconsultation_id" => $this->consultation->id,
            ],
        ];
    }

    /** @return array{0: string, 1: string} */
    private function content(): array
    {
        $c = $this->consultation;
        $doctor = $c->doctor?->name ?? "dokter";
        $when = $c->scheduled_at?->translatedFormat("d M Y, H:i") ?? "";

        return match ($this->type) {
            self::PAYMENT_CONFIRMED => [
                "Pembayaran dikonfirmasi",
                "Konsultasi online dengan {$doctor} terjadwal {$when}. Buka aplikasi saat jadwal tiba untuk chat dan video.",
            ],
            self::PAYMENT_REJECTED => [
                "Bukti pembayaran ditolak",
                "Bukti transfer konsultasi {$c->consult_number} ditolak" .
                    ($this->extra ? ": {$this->extra}" : ".") .
                    " Silakan unggah ulang sebelum batas waktu.",
            ],
            self::STARTED => [
                "Dokter sudah siap",
                "{$doctor} memulai konsultasi online Anda. Buka aplikasi untuk chat atau gabung video.",
            ],
            self::NEW_MESSAGE => [
                "Pesan dari {$doctor}",
                $this->extra ? mb_strimwidth($this->extra, 0, 120, "…") : "Anda menerima pesan baru.",
            ],
            self::COMPLETED => [
                "Konsultasi selesai",
                "Konsultasi dengan {$doctor} sudah selesai. Catatan dokter dapat dilihat di riwayat kunjungan.",
            ],
            default => [
                "Konsultasi dibatalkan",
                "Konsultasi {$c->consult_number} dibatalkan" . ($this->extra ? ": {$this->extra}" : "."),
            ],
        };
    }
}
