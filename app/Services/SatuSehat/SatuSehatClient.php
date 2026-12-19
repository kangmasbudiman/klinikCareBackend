<?php

namespace App\Services\SatuSehat;

use App\Models\SatuSehatLog;
use App\Models\SatuSehatSetting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Klien HTTP SATUSEHAT untuk satu klinik: ambil & simpan token OAuth2,
 * panggil endpoint FHIR, dan catat setiap panggilan di satusehat_logs.
 */
class SatuSehatClient
{
    private array $urls;

    public function __construct(private readonly SatuSehatSetting $setting)
    {
        if (!$setting->hasCredentials()) {
            throw new SatuSehatException("Kredensial SATUSEHAT klinik belum lengkap.");
        }
        $this->urls = config("satusehat.environments.{$setting->environment}")
            ?? throw new SatuSehatException("Lingkungan SATUSEHAT tidak dikenal.");
    }

    public function organizationId(): string
    {
        return $this->setting->organization_id;
    }

    /** GET resource FHIR, mis. get("Patient", ["identifier" => ...]). */
    public function get(string $path, array $query = [], string $action = "lookup", ?Model $subject = null): array
    {
        return $this->send("GET", $path, $query, null, $action, $subject);
    }

    public function post(string $path, array $body, string $action = "create", ?Model $subject = null): array
    {
        return $this->send("POST", $path, [], $body, $action, $subject);
    }

    public function put(string $path, array $body, string $action = "update", ?Model $subject = null): array
    {
        return $this->send("PUT", $path, [], $body, $action, $subject);
    }

    /** Kirim Bundle transaksi FHIR ke endpoint dasar (semua entri berhasil atau tidak sama sekali). */
    public function transaction(array $bundle, ?Model $subject = null): array
    {
        return $this->send("POST", "", [], $bundle, "bundle", $subject, resourceType: "Bundle");
    }

    /** Cari produk di Kamus Farmasi & Alat Kesehatan (KFA). */
    public function searchKfa(string $keyword, int $size = 10): array
    {
        $url = rtrim($this->urls["kfa_url"] ?? "", "/") . "/products/all";
        return $this->send("GET", $url, [
            "page" => 1, "size" => $size, "product_type" => "farmasi", "keyword" => $keyword,
        ], null, "kfa_search", null, resourceType: "KFA");
    }

    public function forgetToken(): void
    {
        Cache::forget($this->tokenCacheKey());
    }

    private function send(string $method, string $path, array $query, ?array $body, string $action, ?Model $subject, bool $retried = false, ?string $resourceType = null): array
    {
        if (str_starts_with($path, "http")) {
            $url = $path; // alamat lengkap (mis. KFA), bukan endpoint FHIR
        } else {
            $path = ltrim($path, "/");
            $url = rtrim($this->urls["fhir_url"], "/") . ($path === "" ? "" : "/{$path}");
        }
        $started = microtime(true);

        try {
            $request = Http::withToken($this->token())
                ->acceptJson()
                ->timeout(config("satusehat.timeout"));
            $response = match ($method) {
                "GET" => $request->get($url, $query),
                "POST" => $request->post($url, $body),
                "PUT" => $request->put($url, $body),
            };
        } catch (ConnectionException $e) {
            $this->log($method, $url, $query, $body, $action, $subject, null, $started, "Tidak dapat terhubung ke SATUSEHAT: {$e->getMessage()}", $resourceType);
            throw new SatuSehatException("Tidak dapat terhubung ke server SATUSEHAT. Coba lagi nanti.");
        }

        // Token kedaluwarsa lebih cepat dari perkiraan: minta ulang sekali
        if ($response->status() === 401 && !$retried) {
            $this->forgetToken();
            return $this->send($method, $path, $query, $body, $action, $subject, true, $resourceType);
        }

        $error = $response->successful() ? null : $this->errorMessage($response);
        $this->log($method, $url, $query, $body, $action, $subject, $response, $started, $error, $resourceType);

        if ($error !== null) {
            throw new SatuSehatException($error, $response->status());
        }

        return $response->json() ?? [];
    }

    private function token(): string
    {
        if ($token = Cache::get($this->tokenCacheKey())) {
            return $token;
        }

        $url = rtrim($this->urls["auth_url"], "/") . "/accesstoken?grant_type=client_credentials";
        $started = microtime(true);
        try {
            $response = Http::asForm()->acceptJson()->timeout(config("satusehat.timeout"))->post($url, [
                "client_id" => $this->setting->client_id,
                "client_secret" => $this->setting->client_secret,
            ]);
        } catch (ConnectionException $e) {
            $this->log("POST", $url, [], null, "token", null, null, $started, "Tidak dapat terhubung ke SATUSEHAT: {$e->getMessage()}", "Token");
            throw new SatuSehatException("Tidak dapat terhubung ke server SATUSEHAT. Coba lagi nanti.");
        }

        $token = $response->json("access_token");
        if (!$response->successful() || !$token) {
            $message = "Gagal mendapatkan token: periksa Client ID & Client Secret ({$response->status()}).";
            $this->log("POST", $url, [], null, "token", null, $response, $started, $message, "Token", false);
            throw new SatuSehatException($message, $response->status());
        }

        // Simpan sedikit lebih pendek dari masa berlaku token
        $ttl = max(60, ((int) $response->json("expires_in", 3600)) - 120);
        Cache::put($this->tokenCacheKey(), $token, $ttl);

        return $token;
    }

    private function tokenCacheKey(): string
    {
        return "satusehat_token:{$this->setting->clinic_id}:{$this->setting->environment}:" . md5((string) $this->setting->client_id);
    }

    /** Pesan error dari OperationOutcome FHIR bila ada. */
    private function errorMessage(Response $response): string
    {
        $issue = $response->json("issue.0");
        $detail = $issue["diagnostics"] ?? ($issue["details"]["text"] ?? null) ?? $response->json("message") ?? $response->json("error_description");
        return "SATUSEHAT menolak permintaan ({$response->status()})" . ($detail ? ": {$detail}" : ".");
    }

    private function log(
        string $method,
        string $url,
        array $query,
        ?array $body,
        string $action,
        ?Model $subject,
        ?Response $response,
        float $started,
        ?string $error,
        ?string $resourceType = null,
        bool $storeResponse = true,
    ): void {
        $path = parse_url($url, PHP_URL_PATH) ?: "";
        SatuSehatLog::create([
            "resource_type" => $resourceType ?? (explode("/", trim(str_replace(parse_url($this->urls["fhir_url"], PHP_URL_PATH) ?: "", "", $path), "/"))[0] ?: "Unknown"),
            "action" => $action,
            "subject_type" => $subject?->getMorphClass(),
            "subject_id" => $subject?->getKey(),
            "http_method" => $method,
            "url" => $query ? $url . "?" . http_build_query($query) : $url,
            "status_code" => $response?->status(),
            "success" => $error === null,
            "error_message" => $error,
            "request_body" => $body,
            // Respons token berisi access_token: jangan disimpan
            "response_body" => $storeResponse ? $response?->json() : null,
            "duration_ms" => (int) round((microtime(true) - $started) * 1000),
        ]);
    }
}
