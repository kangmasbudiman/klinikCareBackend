<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SATUSEHAT tahap 2: status pengiriman kunjungan (Encounter + Condition +
 * Observation) per rekam medis.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table("medical_records", function (Blueprint $table) {
            // null = belum masuk antrean kirim; pending | sending | sent | failed
            $table->string("satusehat_status", 20)->nullable()->index();
            $table->string("satusehat_encounter_id")->nullable();
            $table->json("satusehat_resource_ids")->nullable();
            $table->text("satusehat_error")->nullable();
            $table->unsignedSmallInteger("satusehat_attempts")->default(0);
            $table->timestamp("satusehat_sent_at")->nullable();
            $table->timestamp("satusehat_queued_at")->nullable();
        });
    }

    public function down(): void
    {
        Schema::table("medical_records", function (Blueprint $table) {
            $table->dropIndex(["satusehat_status"]);
            $table->dropColumn([
                "satusehat_status",
                "satusehat_encounter_id",
                "satusehat_resource_ids",
                "satusehat_error",
                "satusehat_attempts",
                "satusehat_sent_at",
                "satusehat_queued_at",
            ]);
        });
    }
};
