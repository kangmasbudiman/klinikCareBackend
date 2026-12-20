<?php

namespace App\Notifications;

use App\Models\SubscriptionOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Ke admin platform: klinik mengunggah bukti transfer, perlu dicek. */
class SubscriptionProofSubmitted extends Notification implements ShouldQueue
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
        $o = $this->order->loadMissing("clinic");
        return (new MailMessage())
            ->subject("Bukti transfer langganan: {$o->clinic->name} ({$o->order_number})")
            ->greeting("Halo, {$notifiable->name}")
            ->line("Klinik **{$o->clinic->name}** ({$o->clinic->code}) mengunggah bukti transfer.")
            ->line("Paket {$o->plan_label} · {$o->months} bulan · Rp" . number_format($o->amount, 0, ",", "."))
            ->action("Cek & konfirmasi", rtrim(config("app.frontend_url", config("app.url")), "/") . "/platform/billing")
            ->line("Pastikan dana sudah masuk ke rekening sebelum mengonfirmasi.");
    }
}
