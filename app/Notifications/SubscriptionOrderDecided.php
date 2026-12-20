<?php

namespace App\Notifications;

use App\Models\SubscriptionOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Ke admin klinik: pembayaran langganan dikonfirmasi atau ditolak. */
class SubscriptionOrderDecided extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public array $backoff = [60, 300];

    public function __construct(private readonly SubscriptionOrder $order) {}

    public function via(object $notifiable): array
    {
        return ["mail"];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $o = $this->order;
        $url = rtrim(config("app.frontend_url", config("app.url")), "/") . "/settings/subscription";
        $mail = (new MailMessage())->greeting("Halo, {$notifiable->name}");

        if ($o->status === SubscriptionOrder::STATUS_PAID) {
            return $mail
                ->subject("Pembayaran langganan Clinexa diterima ({$o->order_number})")
                ->line("Terima kasih, pembayaran paket **{$o->plan_label}** ({$o->months} bulan) sudah kami terima.")
                ->line("Langganan klinik aktif sampai **" . $o->period_end?->translatedFormat("d F Y") . "**.")
                ->action("Lihat langganan", $url);
        }

        return $mail
            ->subject("Pembayaran langganan Clinexa belum dapat dikonfirmasi ({$o->order_number})")
            ->line("Bukti transfer untuk pesanan {$o->order_number} belum dapat kami konfirmasi.")
            ->line("Alasan: " . ($o->admin_note ?: "-"))
            ->line("Silakan buat tagihan baru atau hubungi tim Clinexa.")
            ->action("Buka halaman Langganan", $url);
    }
}
