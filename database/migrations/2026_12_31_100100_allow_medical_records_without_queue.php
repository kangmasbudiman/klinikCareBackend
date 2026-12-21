<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rekam medis dari telemedisin tidak lewat antrean: queue_id boleh kosong,
 * dan visit_channel menandai asal kunjungan ("telemedicine"; null = tatap muka).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table("medical_records", function (Blueprint $table) {
            $table->foreignId("queue_id")->nullable()->change();
            $table->string("visit_channel", 20)->nullable()->after("queue_id");
        });
    }

    public function down(): void
    {
        Schema::table("medical_records", function (Blueprint $table) {
            $table->dropColumn("visit_channel");
        });
    }
};
