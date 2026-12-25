<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Resume medis bertanda tangan elektronik:
 * - doctor_signatures: gambar tanda tangan, SIP, dan PIN dokter
 * - medical_resumes: salinan isi yang terkunci saat ditandatangani
 * - medical_resume_shares: tautan sementara untuk pasien
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create("doctor_signatures", function (Blueprint $table) {
            $table->id();
            $table->foreignId("clinic_id")->constrained()->cascadeOnDelete();
            $table->foreignId("user_id")->unique()->constrained()->cascadeOnDelete();
            $table->string("sip_number", 80);
            $table->mediumText("image"); // JPEG base64 (tanpa awalan data:)
            $table->string("pin"); // hash
            $table->timestamps();
        });

        Schema::create("medical_resumes", function (Blueprint $table) {
            $table->id();
            $table->foreignId("clinic_id")->constrained()->cascadeOnDelete();
            $table->string("resume_number", 30);
            $table->unsignedSmallInteger("version")->default(1);
            $table->string("type", 20); // rawat_jalan | rawat_inap
            // signed | superseded (diganti versi baru)
            $table->string("status", 20)->default("signed");
            $table->foreignId("medical_record_id")->nullable()->constrained()->nullOnDelete();
            $table->foreignId("admission_id")->nullable()->constrained()->nullOnDelete();
            $table->foreignId("patient_id")->constrained()->cascadeOnDelete();
            $table->foreignId("doctor_id")->nullable()->constrained("users")->nullOnDelete();
            // Teks, bukan kolom JSON: MySQL mengurutkan ulang kunci JSON
            // sehingga sidik (hash) isi tidak lagi cocok.
            $table->longText("content");
            $table->string("content_hash", 64);
            $table->mediumText("signature_image");
            $table->string("doctor_name");
            $table->string("sip_number", 80);
            $table->string("verify_token", 48)->unique();
            $table->timestamp("signed_at")->nullable();
            $table->timestamps();

            $table->unique(["clinic_id", "resume_number", "version"]);
            $table->index(["patient_id", "status"]);
        });

        Schema::create("medical_resume_shares", function (Blueprint $table) {
            $table->id();
            $table->foreignId("clinic_id")->constrained()->cascadeOnDelete();
            $table->foreignId("medical_resume_id")->constrained()->cascadeOnDelete();
            $table->string("channel", 20); // whatsapp | email | link
            $table->string("recipient")->nullable();
            $table->string("token_hash", 64)->unique();
            $table->unsignedTinyInteger("failed_attempts")->default(0);
            $table->timestamp("expires_at")->nullable();
            $table->timestamp("opened_at")->nullable();
            $table->foreignId("created_by")->nullable()->constrained("users")->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists("medical_resume_shares");
        Schema::dropIfExists("medical_resumes");
        Schema::dropIfExists("doctor_signatures");
    }
};
