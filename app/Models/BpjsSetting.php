<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Model;

/** Kredensial bridging BPJS PCare milik satu klinik (FKTP). */
class BpjsSetting extends Model
{
    use BelongsToClinic;

    public const ENVIRONMENTS = ["development", "production"];

    protected $table = "bpjs_settings";

    protected $fillable = [
        "environment",
        "cons_id",
        "secret_key",
        "user_key",
        "pcare_username",
        "pcare_password",
        "app_code",
        "provider_code",
        "is_enabled",
        "auto_register",
        "auto_send_visit",
        "last_tested_at",
        "last_test_ok",
        "last_test_message",
    ];

    protected $hidden = ["secret_key", "user_key", "pcare_password"];

    protected $casts = [
        "secret_key" => "encrypted",
        "user_key" => "encrypted",
        "pcare_password" => "encrypted",
        "is_enabled" => "boolean",
        "auto_register" => "boolean",
        "auto_send_visit" => "boolean",
        "last_test_ok" => "boolean",
        "last_tested_at" => "datetime",
    ];

    protected $attributes = [
        "environment" => "development",
        "app_code" => "095",
        "is_enabled" => false,
        "auto_register" => true,
        "auto_send_visit" => true,
    ];

    public static function current(): self
    {
        return static::firstOrNew();
    }

    public function hasCredentials(): bool
    {
        return filled($this->cons_id) && filled($this->secret_key) && filled($this->user_key)
            && filled($this->pcare_username) && filled($this->pcare_password);
    }

    /** Integrasi aktif & siap dipakai. */
    public function isActive(): bool
    {
        return $this->is_enabled && $this->hasCredentials();
    }
}
