<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // MODIFY COLUMN ... ENUM is MySQL-only (tests run on SQLite)
        if (DB::getDriverName() !== "mysql") {
            return;
        }

        DB::statement(
            "ALTER TABLE users MODIFY COLUMN role ENUM('super_admin', 'admin_klinik', 'dokter', 'perawat', 'kasir', 'pasien', 'apoteker') DEFAULT 'pasien'",
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() !== "mysql") {
            return;
        }

        DB::statement(
            "ALTER TABLE users MODIFY COLUMN role ENUM('super_admin', 'admin_klinik', 'dokter', 'perawat', 'kasir', 'pasien') DEFAULT 'pasien'",
        );
    }
};
