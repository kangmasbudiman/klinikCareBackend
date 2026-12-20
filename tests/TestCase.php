<?php

namespace Tests;

use App\Models\Clinic;
use App\Support\ClinicTimezone;
use App\Support\CurrentClinic;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    /** Klinik default tes; data yang dibuat di tes otomatis milik klinik ini. */
    protected ?Clinic $clinic = null;

    protected function setUp(): void
    {
        parent::setUp();

        // ID klinik berulang antar tes (RefreshDatabase) → kosongkan cache zona waktu
        ClinicTimezone::forget();

        if (Schema::hasTable("clinics")) {
            $this->clinic = Clinic::create(["code" => "TEST", "name" => "Klinik Uji"]);
            CurrentClinic::set($this->clinic);
            // Rute tamu (kiosk, aktivasi) menyebut klinik lewat header ini.
            // Untuk user login header diabaikan (klinik diambil dari user).
            $this->withHeaders($this->clinicHeaders());
        }
    }

    /** Header untuk rute tamu (kiosk dll.) di klinik default. */
    protected function clinicHeaders(?Clinic $clinic = null): array
    {
        return ["X-Clinic-Code" => ($clinic ?? $this->clinic)->code];
    }
}
