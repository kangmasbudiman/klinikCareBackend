<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Model;

/**
 * Kredensial SATUSEHAT milik satu klinik (tiap faskes punya sendiri).
 */
class SatuSehatSetting extends Model
{
    use BelongsToClinic;

    public const ENVIRONMENTS = ["sandbox", "production"];

    protected $table = "satusehat_settings";

    protected $fillable = [
        "environment",
        "client_id",
        "client_secret",
        "organization_id",
        "is_enabled",
        "last_tested_at",
        "last_test_ok",
        "last_test_message",
    ];

    protected $hidden = ["client_secret"];

    protected $casts = [
        "client_secret" => "encrypted",
        "is_enabled" => "boolean",
        "last_test_ok" => "boolean",
        "last_tested_at" => "datetime",
    ];

    protected $attributes = [
        "environment" => "sandbox",
        "is_enabled" => false,
    ];

    /** Pengaturan klinik aktif (dibuat kosong bila belum ada). */
    public static function current(): self
    {
        return static::firstOrNew();
    }

    public function hasCredentials(): bool
    {
        return filled($this->client_id) && filled($this->client_secret) && filled($this->organization_id);
    }
}
