<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master kode LOINC (global, semua klinik) untuk pemeriksaan laboratorium &
 * radiologi, dan kode LOINC pada layanan klinik. Dipakai SATUSEHAT untuk
 * ServiceRequest/Observation pemeriksaan penunjang.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create("loinc_codes", function (Blueprint $table) {
            $table->id();
            $table->string("code", 20)->unique();
            $table->string("display");           // nama resmi LOINC (Inggris)
            $table->string("name_id")->nullable(); // nama umum berbahasa Indonesia
            $table->string("category", 20)->index(); // laboratorium | radiologi
            $table->boolean("is_active")->default(true);
            $table->timestamps();
        });

        Schema::table("services", function (Blueprint $table) {
            $table->string("loinc_code", 20)->nullable()->after("category")->index();
            $table->string("loinc_display")->nullable()->after("loinc_code");
        });
    }

    public function down(): void
    {
        Schema::table("services", function (Blueprint $table) {
            $table->dropIndex(["loinc_code"]);
            $table->dropColumn(["loinc_code", "loinc_display"]);
        });
        Schema::dropIfExists("loinc_codes");
    }
};
