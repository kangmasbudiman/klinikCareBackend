<?php

namespace App\Support;

use App\Models\Clinic;

/**
 * Klinik yang sedang aktif untuk request/proses ini.
 *
 * Diisi oleh middleware ResolveClinic (dari user login atau header
 * X-Clinic-Code). Bila kosong, scope tidak memfilter apa pun: itu hanya
 * terjadi di console/seeder, admin platform, dan rute publik tanpa klinik
 * (yang tidak menyentuh data klinik).
 */
final class CurrentClinic
{
    private ?Clinic $clinic = null;

    private static function instance(): self
    {
        return app(self::class);
    }

    public static function get(): ?Clinic
    {
        return self::instance()->clinic;
    }

    public static function id(): ?int
    {
        return self::instance()->clinic?->id;
    }

    public static function set(?Clinic $clinic): void
    {
        self::instance()->clinic = $clinic;
        ClinicTimezone::apply($clinic);
    }

    /** Jalankan $callback dalam konteks klinik tertentu, lalu kembalikan. */
    public static function run(?Clinic $clinic, callable $callback): mixed
    {
        $previous = self::get();
        self::set($clinic);
        try {
            return $callback();
        } finally {
            self::set($previous);
        }
    }
}
