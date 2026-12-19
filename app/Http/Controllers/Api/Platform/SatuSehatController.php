<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Api\SatuSehatController as ClinicSatuSehatController;
use App\Http\Controllers\Api\SatuSehatEncounterController;
use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\MedicalRecord;
use App\Support\CurrentClinic;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin platform melihat panel SATUSEHAT satu klinik (baca saja + tes koneksi).
 *
 * Tiap aksi menjalankan controller SATUSEHAT klinik di dalam konteks klinik
 * tersebut, jadi datanya persis sama dengan yang dilihat admin klinik.
 * Mengubah kredensial atau mengirim data tetap hanya oleh klinik sendiri.
 */
class SatuSehatController extends Controller
{
    public function settings(Clinic $clinic): JsonResponse
    {
        return $this->as($clinic, fn () => app(ClinicSatuSehatController::class)->showSettings());
    }

    public function test(Clinic $clinic): JsonResponse
    {
        return $this->as($clinic, fn () => app(ClinicSatuSehatController::class)->testConnection());
    }

    public function readiness(Clinic $clinic): JsonResponse
    {
        return $this->as($clinic, fn () => app(ClinicSatuSehatController::class)->readiness());
    }

    public function logs(Request $request, Clinic $clinic): JsonResponse
    {
        return $this->as($clinic, fn () => app(ClinicSatuSehatController::class)->logs($request));
    }

    public function encounters(Request $request, Clinic $clinic): JsonResponse
    {
        return $this->as($clinic, fn () => app(SatuSehatEncounterController::class)->index($request));
    }

    public function remote(Clinic $clinic, int $medicalRecord): JsonResponse
    {
        return $this->as($clinic, function () use ($medicalRecord) {
            // Dicari di dalam konteks klinik: rekam medis klinik lain = 404
            $record = MedicalRecord::findOrFail($medicalRecord);
            return app(SatuSehatEncounterController::class)->remote($record);
        });
    }

    private function as(Clinic $clinic, callable $action): JsonResponse
    {
        return CurrentClinic::run($clinic, $action);
    }
}
