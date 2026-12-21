<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Telemedisin: konsultasi online pasien–dokter lewat aplikasi pasien.
 * Alur: pasien booking slot → transfer manual + upload bukti → klinik
 * konfirmasi → chat & video saat jadwal → dokter selesai (rekam medis).
 */
return new class extends Migration {
    public function up(): void
    {
        // Pengaturan per klinik (rekening tujuan transfer, batas waktu bayar)
        Schema::create("telemedicine_settings", function (Blueprint $table) {
            $table->id();
            $table->foreignId("clinic_id")->unique()->constrained()->cascadeOnDelete();
            $table->string("bank_name", 60)->nullable();
            $table->string("account_number", 40)->nullable();
            $table->string("account_name", 120)->nullable();
            $table->unsignedSmallInteger("payment_window_minutes")->default(60);
            $table->string("payment_instructions", 500)->nullable();
            $table->timestamps();
        });

        // Dokter yang membuka telemedisin, tarif & durasi per sesi
        Schema::create("telemedicine_doctors", function (Blueprint $table) {
            $table->id();
            $table->foreignId("clinic_id")->constrained()->cascadeOnDelete();
            $table->foreignId("doctor_id")->constrained("users")->cascadeOnDelete();
            $table->foreignId("department_id")->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger("fee")->default(0);
            $table->unsignedSmallInteger("duration_minutes")->default(15);
            $table->boolean("is_active")->default(true);
            $table->string("bio", 500)->nullable();
            $table->timestamps();

            $table->unique(["clinic_id", "doctor_id"]);
        });

        Schema::create("teleconsultations", function (Blueprint $table) {
            $table->id();
            $table->foreignId("clinic_id")->constrained()->cascadeOnDelete();
            $table->string("consult_number", 30)->unique();
            $table->foreignId("patient_id")->constrained()->cascadeOnDelete();
            $table->foreignId("doctor_id")->constrained("users");
            $table->foreignId("department_id")->nullable()->constrained()->nullOnDelete();
            $table->dateTime("scheduled_at");
            $table->unsignedSmallInteger("duration_minutes");
            $table->unsignedInteger("fee");
            $table->text("complaint");
            // pending_payment → awaiting_confirmation → confirmed → in_progress → completed
            // atau: rejected (bukti ditolak, bisa upload ulang), cancelled, expired
            $table->string("status", 30)->default("pending_payment");
            $table->timestamp("payment_due_at")->nullable();
            $table->string("proof_path")->nullable();
            $table->string("payer_name", 120)->nullable();
            $table->string("payer_bank", 60)->nullable();
            $table->date("transfer_date")->nullable();
            $table->timestamp("submitted_at")->nullable();
            $table->foreignId("payment_confirmed_by")->nullable()->constrained("users")->nullOnDelete();
            $table->timestamp("payment_confirmed_at")->nullable();
            $table->string("payment_note", 500)->nullable();
            $table->foreignId("invoice_id")->nullable()->constrained()->nullOnDelete();
            $table->string("room_name", 80)->unique();
            $table->timestamp("started_at")->nullable();
            $table->timestamp("ended_at")->nullable();
            $table->foreignId("medical_record_id")->nullable()->constrained()->nullOnDelete();
            $table->string("cancel_reason", 500)->nullable();
            $table->foreignId("cancelled_by")->nullable()->constrained("users")->nullOnDelete();
            $table->timestamps();

            $table->index(["clinic_id", "status"]);
            $table->index(["doctor_id", "scheduled_at"]);
            $table->index(["patient_id", "scheduled_at"]);
        });

        Schema::create("teleconsultation_messages", function (Blueprint $table) {
            $table->id();
            $table->foreignId("clinic_id")->constrained()->cascadeOnDelete();
            $table->foreignId("teleconsultation_id")->constrained()->cascadeOnDelete();
            $table->foreignId("sender_id")->nullable()->constrained("users")->nullOnDelete();
            // patient | doctor | staff | system
            $table->string("sender_type", 10);
            $table->text("body")->nullable();
            $table->string("attachment_path")->nullable();
            $table->string("attachment_mime", 60)->nullable();
            $table->timestamp("read_at")->nullable();
            $table->timestamps();

            $table->index(["teleconsultation_id", "id"]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists("teleconsultation_messages");
        Schema::dropIfExists("teleconsultations");
        Schema::dropIfExists("telemedicine_doctors");
        Schema::dropIfExists("telemedicine_settings");
    }
};
