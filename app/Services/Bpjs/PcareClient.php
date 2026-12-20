<?php

namespace App\Services\Bpjs;

use App\Models\BpjsLog;
use App\Models\BpjsSetting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use LZCompressor\LZString;

/**
 * Klien web service BPJS PCare (FKTP) untuk satu klinik.
 *
 * Setiap permintaan ditandatangani HMAC-SHA256 (cons-id & timestamp);
 * isi "response" dari BPJS terenkripsi AES-256-CBC lalu dikompres LZString,
 * jadi didekripsi di sini sebelum dikembalikan. Semua panggilan dicatat di bpjs_logs.
 */
class PcareClient
{
    private string $baseUrl;

    public function __construct(private readonly BpjsSetting $setting)
    {
        if (!$setting->hasCredentials()) {
            throw new BpjsException("Kredensial BPJS PCare klinik belum lengkap.");
        }
        $this->baseUrl = rtrim(config("bpjs.environments.{$setting->environment}.pcare_url")
            ?? throw new BpjsException("Lingkungan BPJS tidak dikenal."), "/");
    }

    public function get(string $path, string $service, string $action = "lookup", ?Model $subject = null): mixed
    {
        return $this->send("GET", $path, null, $service, $action, $subject);
    }

    public function post(string $path, array $body, string $service, string $action = "create", ?Model $subject = null): mixed
    {
        return $this->send("POST", $path, $body, $service, $action, $subject);
    }

    public function put(string $path, array $body, string $service, string $action = "update", ?Model $subject = null): mixed
    {
        return $this->send("PUT", $path, $body, $service, $action, $subject);
    }

    public function delete(string $path, string $service, string $action = "delete", ?Model $subject = null): mixed
    {
        return $this->send("DELETE", $path, null, $service, $action, $subject);
    }

    /** Header bertanda tangan sesuai spesifikasi API JKN. */
    public function headers(int $timestamp): array
    {
        $s = $this->setting;
        $signature = base64_encode(hash_hmac("sha256", "{$s->cons_id}&{$timestamp}", $s->secret_key, true));

        return [
            "X-cons-id" => $s->cons_id,
            "X-timestamp" => (string) $timestamp,
            "X-signature" => $signature,
            "X-authorization" => "Basic " . base64_encode("{$s->pcare_username}:{$s->pcare_password}:{$s->app_code}"),
            "user_key" => $s->user_key,
        ];
    }

    /** Dekripsi isi "response" BPJS: AES-256-CBC (kunci = consid+secret+timestamp) lalu LZString. */
    public static function decrypt(string $payload, string $consId, string $secret, int|string $timestamp): ?string
    {
        $key = hash("sha256", $consId . $secret . $timestamp, true);
        $iv = substr($key, 0, 16);
        $decrypted = openssl_decrypt(base64_decode($payload), "AES-256-CBC", $key, OPENSSL_RAW_DATA, $iv);
        if ($decrypted === false) {
            return null;
        }
        return LZString::decompressFromEncodedURIComponent($decrypted);
    }

    /** Kebalikan decrypt(); dipakai untuk pengujian. */
    public static function encrypt(string $plain, string $consId, string $secret, int|string $timestamp): string
    {
        $key = hash("sha256", $consId . $secret . $timestamp, true);
        $compressed = LZString::compressToEncodedURIComponent($plain);
        return base64_encode(openssl_encrypt($compressed, "AES-256-CBC", $key, OPENSSL_RAW_DATA, substr($key, 0, 16)));
    }

    private function send(string $method, string $path, ?array $body, string $service, string $action, ?Model $subject): mixed
    {
        $url = $this->baseUrl . "/" . ltrim($path, "/");
        $timestamp = time();
        $started = microtime(true);

        try {
            $request = Http::withHeaders($this->headers($timestamp))
                ->acceptJson()
                ->timeout(config("bpjs.timeout"));
            if ($body !== null) {
                // PCare meminta body JSON dengan Content-Type text/plain
                $request = $request->withBody(json_encode($body), "text/plain");
            }
            $response = match ($method) {
                "GET" => $request->get($url),
                "POST" => $request->post($url),
                "PUT" => $request->put($url),
                "DELETE" => $request->delete($url),
            };
        } catch (ConnectionException $e) {
            $this->log($method, $url, $body, $service, $action, $subject, null, null, null, $started, "Tidak dapat terhubung ke BPJS: {$e->getMessage()}");
            throw new BpjsException("Tidak dapat terhubung ke server BPJS. Coba lagi nanti.");
        }

        $json = $response->json();
        $meta = is_array($json) ? ($json["metaData"] ?? $json["metadata"] ?? []) : [];
        $metaCode = isset($meta["code"]) ? (int) $meta["code"] : null;
        $data = is_array($json) ? ($json["response"] ?? null) : null;

        if (is_string($data) && $data !== "") {
            $plain = self::decrypt($data, $this->setting->cons_id, $this->setting->secret_key, $timestamp);
            $decoded = $plain !== null ? json_decode($plain, true) : null;
            $data = $decoded ?? $plain;
        }

        $error = null;
        if (!$response->successful() && $metaCode === null) {
            $error = "BPJS menolak permintaan ({$response->status()}).";
            if ($response->status() === 401 || $response->status() === 403) {
                $error = "Akses ditolak BPJS ({$response->status()}): periksa Cons ID, Secret Key, User Key, dan akun PCare.";
            }
        } elseif ($metaCode !== null && ($metaCode < 200 || $metaCode >= 300)) {
            $error = "BPJS: " . $this->metaMessage($meta, $data);
        }

        $this->log($method, $url, $body, $service, $action, $subject, $response, $metaCode, $data, $started, $error);

        if ($error !== null) {
            throw new BpjsException($error, $metaCode);
        }

        return $data;
    }

    /** Pesan error PCare; detail per field sering ada di "response" berupa daftar. */
    private function metaMessage(array $meta, mixed $data): string
    {
        $message = trim((string) ($meta["message"] ?? "permintaan ditolak"));
        if (is_array($data)) {
            $details = collect(array_is_list($data) ? $data : [$data])
                ->map(fn ($d) => is_array($d) ? trim(($d["field"] ?? "") . " " . ($d["message"] ?? "")) : (string) $d)
                ->filter()
                ->implode("; ");
            if ($details !== "" && !str_contains($message, $details)) {
                $message .= " — {$details}";
            }
        }
        return $message . (isset($meta["code"]) ? " ({$meta["code"]})" : "");
    }

    private function log(string $method, string $url, ?array $body, string $service, string $action, ?Model $subject, ?Response $response, ?int $metaCode, mixed $data, float $started, ?string $error): void
    {
        BpjsLog::create([
            "service" => $service,
            "action" => $action,
            "subject_type" => $subject?->getMorphClass(),
            "subject_id" => $subject?->getKey(),
            "http_method" => $method,
            "url" => mb_substr($url, 0, 500),
            "status_code" => $response?->status(),
            "meta_code" => $metaCode,
            "success" => $error === null,
            "error_message" => $error,
            "request_body" => $body,
            "response_body" => is_array($data) ? $data : ($data === null ? null : ["raw" => mb_substr((string) $data, 0, 2000)]),
            "duration_ms" => (int) round((microtime(true) - $started) * 1000),
        ]);
    }
}
