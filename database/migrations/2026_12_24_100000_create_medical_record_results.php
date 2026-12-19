<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hasil pemeriksaan penunjang (laboratorium/radiologi) per layanan pada kunjungan.
 * Disimpan terpisah dari medical_record_services karena baris layanan dibuat
 * ulang setiap rekam medis disimpan.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create("medical_record_results", function (Blueprint $table) {
            $table->id();
            $table->foreignId("clinic_id")->constrained()->cascadeOnDelete();
            $table->foreignId("medical_record_id")->constrained()->cascadeOnDelete();
            $table->foreignId("service_id")->constrained()->cascadeOnDelete();
            $table->string("category", 20);              // laboratorium | radiologi
            $table->string("loinc_code", 20)->nullable();
            $table->string("loinc_display")->nullable();
            $table->string("value")->nullable();          // angka atau teks (mis. "Negatif")
            $table->string("unit", 30)->nullable();
            $table->string("reference_range", 100)->nullable();
            $table->string("interpretation", 2)->nullable(); // N | H | L | A
            $table->text("conclusion")->nullable();       // kesimpulan / expertise radiologi
            $table->timestamp("observed_at")->nullable();
            $table->foreignId("performer_id")->nullable()->constrained("users")->nullOnDelete();

            $table->string("satusehat_status", 10)->nullable()->index();
            $table->json("satusehat_resource_ids")->nullable();
            $table->text("satusehat_error")->nullable();
            $table->unsignedTinyInteger("satusehat_attempts")->default(0);
            $table->timestamp("satusehat_sent_at")->nullable();
            $table->timestamp("satusehat_queued_at")->nullable();
            $table->timestamps();

            $table->unique(["medical_record_id", "service_id"]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists("medical_record_results");
    }
};
