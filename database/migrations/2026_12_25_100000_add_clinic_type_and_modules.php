<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table("clinics", function (Blueprint $table) {
            $table->string("type", 30)->default("umum")->after("name");
            $table->json("modules")->nullable()->after("type");
        });

        // Klinik lama: semua modul yang sudah ada tetap aktif (tidak ada menu yang hilang)
        DB::table("clinics")->update([
            "modules" => json_encode(["farmasi", "penunjang", "antrian_mandiri", "satusehat", "surat_medis"]),
        ]);
    }

    public function down(): void
    {
        Schema::table("clinics", function (Blueprint $table) {
            $table->dropColumn(["type", "modules"]);
        });
    }
};
