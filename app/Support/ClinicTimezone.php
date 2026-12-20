<?php

namespace App\Support;

use App\Models\Clinic;
use App\Models\ClinicSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Zona waktu mengikuti klinik aktif (Pengaturan Klinik → Zona Waktu),
 * default Asia/Jakarta. Server/DB tetap UTC; yang diubah hanya zona waktu
 * PHP + sesi MySQL selama klinik aktif, sehingga today()/now(), tanggal
 * antrian, dan "hari ini" di laporan sesuai jam dinding klinik.
 *
 * Kolom TIMESTAMP disimpan MySQL dalam UTC dan dikonversi sesuai sesi,
 * jadi data lama tetap benar. Tanpa klinik (admin platform, console)
 * kembali ke zona waktu bawaan aplikasi.
 */
final class ClinicTimezone
{
    public const DEFAULT = "Asia/Jakarta";

    /** @var array<int,string> */
    private static array $cache = [];
    private static ?string $base = null;
    private static ?string $dbOffset = null;

    public static function for(?Clinic $clinic): string
    {
        if (!$clinic) {
            return self::base();
        }
        return self::$cache[$clinic->id] ??= self::resolve($clinic->id);
    }

    public static function apply(?Clinic $clinic): void
    {
        $tz = self::for($clinic);
        if (date_default_timezone_get() !== $tz) {
            date_default_timezone_set($tz);
            config(["app.timezone" => $tz]);
        }
        self::syncDatabase($tz);
    }

    public static function forget(?int $clinicId = null): void
    {
        if ($clinicId === null) {
            self::$cache = [];
        } else {
            unset(self::$cache[$clinicId]);
        }
    }

    /** Koneksi (ulang) DB: sesi kembali ke default server, terapkan lagi. */
    public static function connectionReset(): void
    {
        self::$dbOffset = null;
        if (date_default_timezone_get() !== self::base()) {
            self::syncDatabase(date_default_timezone_get());
        }
    }

    private static function base(): string
    {
        return self::$base ??= (string) config("app.timezone", "UTC");
    }

    private static function resolve(int $clinicId): string
    {
        $tz = ClinicSetting::withoutGlobalScopes()
            ->where("clinic_id", $clinicId)
            ->value("timezone");
        return is_string($tz) && in_array($tz, timezone_identifiers_list(), true)
            ? $tz
            : self::DEFAULT;
    }

    /** Sesi MySQL memakai offset (tabel nama zona belum tentu dimuat). */
    private static function syncDatabase(string $tz): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== "mysql") {
            return;
        }
        $offset = CarbonImmutable::now($tz)->format("P");
        if (self::$dbOffset === $offset) {
            return;
        }
        $connection->statement("SET time_zone = ?", [$offset]);
        self::$dbOffset = $offset;
    }
}
