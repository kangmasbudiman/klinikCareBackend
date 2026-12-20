<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Pengaturan global milik admin platform (bukan per klinik), disimpan
 * sebagai key → JSON. Dibaca sering, jadi di-cache.
 */
class PlatformSetting extends Model
{
    protected $fillable = ["key", "value"];

    protected $casts = ["value" => "array"];

    public static function getValue(string $key, mixed $default = null): mixed
    {
        $value = Cache::rememberForever("platform_setting:{$key}", function () use ($key) {
            // Bungkus agar nilai null tetap ter-cache
            return ["v" => static::where("key", $key)->value("value")];
        })["v"];

        if ($value === null) {
            return $default;
        }
        return is_string($value) ? json_decode($value, true) : $value;
    }

    public static function setValue(string $key, mixed $value): void
    {
        static::updateOrCreate(["key" => $key], ["value" => $value]);
        Cache::forget("platform_setting:{$key}");
    }
}
