<?php

namespace App\Notifications\Channels;

use App\Models\DeviceToken;
use App\Services\FcmClient;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Delivers a notification as a phone push via FCM. A notification using
 * this channel must implement toFcm($notifiable): array with keys
 * title, body and (optional) data.
 *
 * Never throws: a push failure must not break the request that caused it
 * (e.g. staff calling the next queue).
 */
class FcmChannel
{
    public function __construct(private FcmClient $fcm) {}

    public function send(object $notifiable, Notification $notification): void
    {
        if (!$this->fcm->isConfigured()) {
            return;
        }

        $tokens = $notifiable->routeNotificationFor("fcm", $notification) ?: [];
        if (!$tokens) {
            return;
        }

        $message = $notification->toFcm($notifiable);

        foreach ($tokens as $token) {
            try {
                $result = $this->fcm->send(
                    $token,
                    $message["title"],
                    $message["body"],
                    $message["data"] ?? [],
                );
                if ($result === "invalid_token") {
                    DeviceToken::where("token", $token)->delete();
                } elseif ($result === "sent") {
                    DeviceToken::where("token", $token)->update(["last_used_at" => now()]);
                }
            } catch (Throwable $e) {
                Log::warning("FCM push error", ["message" => $e->getMessage()]);
            }
        }
    }
}
