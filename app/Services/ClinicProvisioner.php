<?php

namespace App\Services;

use App\Models\Clinic;
use App\Models\ClinicSetting;
use App\Models\User;
use App\Support\CurrentClinic;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Membuat klinik pelanggan baru lengkap dengan pengaturan awal,
 * peran (Hak Akses) bawaan, dan akun admin pertamanya.
 */
class ClinicProvisioner
{
    /**
     * @param array{code:string,name:string,plan?:string,subscription_ends_at?:?string,
     *   contact_name?:?string,contact_phone?:?string,contact_email?:?string,notes?:?string} $clinicData
     * @param array{name:string,email:string,password:string} $admin
     */
    public function provision(array $clinicData, array $admin): Clinic
    {
        return DB::transaction(function () use ($clinicData, $admin) {
            $clinic = Clinic::create([
                ...$clinicData,
                "code" => strtoupper($clinicData["code"]),
            ]);

            CurrentClinic::run($clinic, function () use ($clinic, $admin) {
                ClinicSetting::create([
                    "name" => $clinic->name,
                    "operational_hours" => ClinicSetting::defaultOperationalHours(),
                ]);

                (new RoleSeeder())->run();

                $user = new User([
                    "name" => $admin["name"],
                    "email" => $admin["email"],
                    "password" => $admin["password"],
                    "role" => User::ROLE_SUPER_ADMIN,
                    "is_active" => true,
                ]);
                $user->save();
            });

            return $clinic;
        });
    }
}
