<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Klinik bisa memilih tampil / tidak di pencarian klinik aplikasi pasien. */
return new class extends Migration {
    public function up(): void
    {
        Schema::table("clinic_settings", function (Blueprint $table) {
            $table->boolean("listed_in_app")->default(true)->after("description");
        });
    }

    public function down(): void
    {
        Schema::table("clinic_settings", function (Blueprint $table) {
            $table->dropColumn("listed_in_app");
        });
    }
};
