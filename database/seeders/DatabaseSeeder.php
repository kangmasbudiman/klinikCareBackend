<?php

namespace Database\Seeders;

use App\Models\Clinic;
use App\Support\CurrentClinic;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Data global (permission, ICD) lalu satu klinik demo berisi data contoh.
     * Klinik pelanggan berikutnya dibuat lewat panel platform atau
     * `php artisan clinic:create`.
     */
    public function run(): void
    {
        $this->call([PermissionSeeder::class, IcdCodeSeeder::class, LoincCodeSeeder::class]);

        $clinic = Clinic::firstOrCreate(
            ["code" => "KLINIK1"],
            ["name" => "Klinik Demo", "plan" => Clinic::PLAN_PRO],
        );

        CurrentClinic::run($clinic, fn() => $this->call([
            RoleSeeder::class,
            UserSeeder::class,
            DepartmentSeeder::class,
            ServiceSeeder::class,
            ClinicSettingSeeder::class,
        ]));
    }
}
