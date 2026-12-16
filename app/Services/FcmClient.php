<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Minimal Firebase Cloud Messaging (HTTP v1) sender.
 *
 * Configure with FCM_CREDENTIALS = path to the Firebase service account
 * JSON (Firebase console > Project settings > Service accounts). Without
 * it, push is simply skipped and notifications stay in-app only.
 */
class FcmClient
{
    private ?array $credentials = null;

    public function isConfigured(): bool
    {
        return $this->credentials() !== null;
    }

    /**
     * Send one message to one device.
     *
     * @return string "sent", "invalid_token" (caller should forget the
     *                token) or "failed"
     */
    public function send(string $token, string $title, string $body, array $data = []): string
    {
        $credentials = $this->credentials();
        if (!$credentials) {
            return "failed";
        }

        $response = Http::timeout(5)
            ->withToken($this->accessToken($credentials))
            ->post(
                "https://fcm.googleapis.com/v1/projects/{$credentials["project_id"]}/messages:send",
                [
                    "message" => [
                        "token" => $token,
                        "notification" => ["title" => $title, "body" => $body],
                        // FCM data values must be strings
                        "data" => array_map("strval", $data),
                        "android" => [
                            "priority" => "high",
                            "notification" => ["sound" => "default"],
                        ],
                        "apns" => [
                            "payload" => ["aps" => ["sound" => "default"]],
                        ],
                    ],
                ],
            );

        if ($response->successful()) {
            return "sent";
        }

        $errorCode = $response->json("error.details.0.errorCode")
            ?? $response->json("error.status");
        if ($response->status() === 404 || in_array($errorCode, ["UNREGISTERED", "INVALID_ARGUMENT"], true)) {
            return "invalid_token";
        }

        Log::warning("FCM send failed", [
            "status" => $response->status(),
            "error" => $response->json("error.message"),
        ]);

        return "failed";
    }

    private function credentials(): ?array
    {
        if ($this->credentials !== null) {
            return $this->credentials;
        }

        $path = config("services.fcm.credentials");
        if (!$path) {
            return null;
        }
        if (!str_starts_with($path, "/")) {
            $path = base_path($path);
        }
        if (!is_readable($path)) {
            Log::warning("FCM credentials file not readable", ["path" => $path]);
            return null;
        }

        $json = json_decode((string) file_get_contents($path), true);
        if (!isset($json["project_id"], $json["client_email"], $json["private_key"])) {
            Log::warning("FCM credentials file is not a service account key");
            return null;
        }

        return $this->credentials = $json;
    }

    /**
     * OAuth access token for the service account, cached until shortly
     * before it expires (Google issues them for one hour).
     */
    private function accessToken(array $credentials): string
    {
        return Cache::remember(
            "fcm-access-token:" . sha1($credentials["client_email"]),
            now()->addMinutes(50),
            function () use ($credentials) {
                $response = Http::asForm()
                    ->timeout(5)
                    ->post($credentials["token_uri"] ?? "https://oauth2.googleapis.com/token", [
                        "grant_type" => "urn:ietf:params:oauth:grant-type:jwt-bearer",
                        "assertion" => $this->signedJwt($credentials),
                    ]);

                $token = $response->json("access_token");
                if (!$token) {
                    throw new RuntimeException("Could not get FCM access token: " . $response->body());
                }

                return $token;
            },
        );
    }

    private function signedJwt(array $credentials): string
    {
        $now = time();
        $segments = [
            $this->base64Url(json_encode(["alg" => "RS256", "typ" => "JWT"])),
            $this->base64Url(json_encode([
                "iss" => $credentials["client_email"],
                "scope" => "https://www.googleapis.com/auth/firebase.messaging",
                "aud" => $credentials["token_uri"] ?? "https://oauth2.googleapis.com/token",
                "iat" => $now,
                "exp" => $now + 3600,
            ])),
        ];

        $signature = "";
        if (!openssl_sign(implode(".", $segments), $signature, $credentials["private_key"], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException("Could not sign FCM JWT");
        }
        $segments[] = $this->base64Url($signature);

        return implode(".", $segments);
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), "+/", "-_"), "=");
    }
}
