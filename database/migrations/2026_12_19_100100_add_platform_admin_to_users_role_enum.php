<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Peran pemilik aplikasi (multi-tenant) di kolom ENUM users.role (MySQL). */
return new class extends Migration {
    public function up(): void
    {
        if (DB::getDriverName() !== "mysql") {
            return;
        }

        DB::statement(
            "ALTER TABLE users MODIFY COLUMN role ENUM('super_admin', 'admin_klinik', 'dokter', 'perawat', 'kasir', 'pasien', 'apoteker', 'platform_admin') DEFAULT 'pasien'",
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== "mysql") {
            return;
        }

        DB::table("users")->where("role", "platform_admin")->delete();
        DB::statement(
            "ALTER TABLE users MODIFY COLUMN role ENUM('super_admin', 'admin_klinik', 'dokter', 'perawat', 'kasir', 'pasien', 'apoteker') DEFAULT 'pasien'",
        );
    }
};
