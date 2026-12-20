<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ClinicSetting;
use App\Models\Department;
use App\Models\DoctorSchedule;
use App\Models\Medicine;
use App\Models\Queue;
use App\Models\QueueSetting;
use App\Models\SatuSehatSetting;
use App\Models\Service;
use App\Models\User;
use App\Support\CurrentClinic;
use Illuminate\Http\JsonResponse;

/**
 * Checklist "Mulai di sini" untuk klinik baru: tiap langkah dianggap selesai
 * dari data yang sudah ada, jadi tidak perlu dicentang manual.
 */
class OnboardingController extends Controller
{
    public function show(): JsonResponse
    {
        $setting = ClinicSetting::getInstance();
        $satusehat = SatuSehatSetting::current();

        $steps = [
            [
                "key" => "profile",
                "title" => "Lengkapi profil klinik",
                "description" => "Alamat dan nomor telepon klinik.",
                "href" => "/master/clinic",
                "done" => filled($setting->address) && filled($setting->phone),
                "optional" => false,
            ],
            [
                "key" => "departments",
                "title" => "Buat departemen/poli",
                "description" => "Misalnya Poli Umum, Poli Gigi, KIA.",
                "href" => "/master/departments",
                "done" => Department::exists(),
                "optional" => false,
            ],
            [
                "key" => "doctors",
                "title" => "Tambahkan akun dokter & staf",
                "description" => "Minimal satu dokter; tambahkan juga perawat, kasir, apoteker.",
                "href" => "/users",
                "done" => User::where("role", User::ROLE_DOKTER)->exists(),
                "optional" => false,
            ],
            [
                "key" => "schedules",
                "title" => "Atur jadwal dokter",
                "description" => "Jadwal praktik dokter per poli.",
                "href" => "/schedules",
                "done" => DoctorSchedule::exists(),
                "optional" => false,
            ],
            [
                "key" => "services",
                "title" => "Isi layanan & tarif",
                "description" => "Konsultasi, tindakan, laboratorium, radiologi.",
                "href" => "/master/services",
                "done" => Service::exists(),
                "optional" => false,
            ],
            [
                "key" => "queue",
                "title" => "Atur antrian poli",
                "description" => "Prefix dan nomor awal antrian tiap poli.",
                "href" => "/queue/settings",
                "done" => QueueSetting::exists(),
                "optional" => false,
            ],
            [
                "key" => "medicines",
                "title" => "Isi master obat",
                "description" => "Jika klinik punya apotek. Pilih kode KFA saat mengetik nama obat.",
                "href" => "/pharmacy/medicines",
                "done" => Medicine::exists(),
                "optional" => true,
            ],
            [
                "key" => "satusehat",
                "title" => "Hubungkan SATUSEHAT",
                "description" => "Isi kredensial dari portal SATUSEHAT lalu tes koneksi.",
                "href" => "/master/satusehat",
                "done" => (bool) $satusehat->last_test_ok,
                "optional" => true,
            ],
            [
                "key" => "first_visit",
                "title" => "Layani pasien pertama",
                "description" => "Ambil antrian, periksa, lalu bayar di kasir.",
                "href" => "/queue",
                "done" => Queue::exists(),
                "optional" => false,
            ],
        ];

        // Langkah milik modul yang tidak aktif tidak ditampilkan
        $clinic = CurrentClinic::get();
        $moduleOf = ["medicines" => "farmasi", "satusehat" => "satusehat"];
        $steps = array_values(array_filter(
            $steps,
            fn ($s) => !isset($moduleOf[$s["key"]]) || !$clinic || $clinic->hasModule($moduleOf[$s["key"]]),
        ));

        $required = array_filter($steps, fn ($s) => !$s["optional"]);

        return response()->json([
            "success" => true,
            "data" => [
                "steps" => $steps,
                "completed" => count(array_filter($steps, fn ($s) => $s["done"])),
                "total" => count($steps),
                "all_required_done" => collect($required)->every(fn ($s) => $s["done"]),
            ],
        ]);
    }
}
