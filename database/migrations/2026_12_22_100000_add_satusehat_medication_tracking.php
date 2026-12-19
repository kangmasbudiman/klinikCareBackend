<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SATUSEHAT: kode KFA obat (syarat Medication/MedicationRequest) dan status
 * pengiriman penyerahan obat (MedicationDispense) per resep.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table("medicines", function (Blueprint $table) {
            $table->string("kfa_code", 20)->nullable()->index();
            $table->string("kfa_name")->nullable();
        });

        Schema::table("prescriptions", function (Blueprint $table) {
            // null = belum perlu dikirim; pending | sending | sent | failed
            $table->string("satusehat_status", 20)->nullable()->index();
            $table->json("satusehat_resource_ids")->nullable();
            $table->text("satusehat_error")->nullable();
            $table->unsignedSmallInteger("satusehat_attempts")->default(0);
            $table->timestamp("satusehat_sent_at")->nullable();
            $table->timestamp("satusehat_queued_at")->nullable();
        });
    }

    public function down(): void
    {
        Schema::table("medicines", function (Blueprint $table) {
            $table->dropIndex(["kfa_code"]);
            $table->dropColumn(["kfa_code", "kfa_name"]);
        });
        Schema::table("prescriptions", function (Blueprint $table) {
            $table->dropIndex(["satusehat_status"]);
            $table->dropColumn([
                "satusehat_status", "satusehat_resource_ids", "satusehat_error",
                "satusehat_attempts", "satusehat_sent_at", "satusehat_queued_at",
            ]);
        });
    }
};
