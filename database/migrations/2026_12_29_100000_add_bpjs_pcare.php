<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bridging BPJS Kesehatan (PCare FKTP): kredensial per klinik, log panggilan,
 * pemetaan kode poli/dokter PCare, serta status pendaftaran & kunjungan.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create("bpjs_settings", function (Blueprint $table) {
            $table->id();
            $table->foreignId("clinic_id")->unique()->constrained("clinics")->restrictOnDelete();
            $table->string("environment", 20)->default("development"); // development | production
            $table->string("cons_id", 50)->nullable();
            $table->text("secret_key")->nullable(); // terenkripsi
            $table->text("user_key")->nullable(); // terenkripsi
            $table->string("pcare_username", 100)->nullable();
            $table->text("pcare_password")->nullable(); // terenkripsi
            $table->string("app_code", 10)->default("095");
            $table->string("provider_code", 20)->nullable(); // kode PPK FKTP klinik
            $table->boolean("is_enabled")->default(false);
            $table->boolean("auto_register")->default(true); // daftar otomatis saat antrian dibuat
            $table->boolean("auto_send_visit")->default(true); // kirim kunjungan saat pemeriksaan selesai
            $table->timestamp("last_tested_at")->nullable();
            $table->boolean("last_test_ok")->nullable();
            $table->string("last_test_message", 500)->nullable();
            $table->timestamps();
        });

        Schema::create("bpjs_logs", function (Blueprint $table) {
            $table->id();
            $table->foreignId("clinic_id")->constrained("clinics")->restrictOnDelete();
            $table->string("service", 40); // peserta, pendaftaran, kunjungan, dokter, poli, ...
            $table->string("action", 30);
            $table->nullableMorphs("subject");
            $table->string("http_method", 10);
            $table->string("url", 500);
            $table->unsignedSmallInteger("status_code")->nullable();
            $table->smallInteger("meta_code")->nullable();
            $table->boolean("success");
            $table->text("error_message")->nullable();
            $table->json("request_body")->nullable();
            $table->json("response_body")->nullable();
            $table->unsignedInteger("duration_ms")->nullable();
            $table->timestamp("created_at")->nullable();
            $table->index(["clinic_id", "created_at"]);
        });

        Schema::table("users", function (Blueprint $table) {
            $table->string("bpjs_doctor_code", 20)->nullable();
        });

        Schema::table("departments", function (Blueprint $table) {
            $table->string("bpjs_poli_code", 10)->nullable();
        });

        Schema::table("queues", function (Blueprint $table) {
            $table->string("bpjs_status", 20)->nullable(); // pending|sending|registered|failed|cancelled
            $table->string("bpjs_queue_no", 20)->nullable(); // noUrut PCare
            $table->string("bpjs_card_no", 20)->nullable();
            $table->string("bpjs_poli_code", 10)->nullable();
            $table->text("bpjs_error")->nullable();
            $table->unsignedTinyInteger("bpjs_attempts")->default(0);
            $table->timestamp("bpjs_queued_at")->nullable();
            $table->index(["clinic_id", "bpjs_status"]);
        });

        Schema::table("medical_records", function (Blueprint $table) {
            $table->string("bpjs_status", 20)->nullable(); // pending|sending|sent|failed
            $table->string("bpjs_visit_no", 30)->nullable(); // noKunjungan PCare
            $table->string("bpjs_awareness_code", 5)->nullable(); // kdSadar
            $table->string("bpjs_discharge_code", 5)->nullable(); // kdStatusPulang
            $table->text("bpjs_error")->nullable();
            $table->unsignedTinyInteger("bpjs_attempts")->default(0);
            $table->timestamp("bpjs_queued_at")->nullable();
            $table->timestamp("bpjs_sent_at")->nullable();
            $table->index(["clinic_id", "bpjs_status"]);
        });
    }

    public function down(): void
    {
        Schema::table("medical_records", function (Blueprint $t) {
            $t->dropIndex(["clinic_id", "bpjs_status"]);
            $t->dropColumn(["bpjs_status", "bpjs_visit_no", "bpjs_awareness_code", "bpjs_discharge_code", "bpjs_error", "bpjs_attempts", "bpjs_queued_at", "bpjs_sent_at"]);
        });
        Schema::table("queues", function (Blueprint $t) {
            $t->dropIndex(["clinic_id", "bpjs_status"]);
            $t->dropColumn(["bpjs_status", "bpjs_queue_no", "bpjs_card_no", "bpjs_poli_code", "bpjs_error", "bpjs_attempts", "bpjs_queued_at"]);
        });
        Schema::table("departments", fn(Blueprint $t) => $t->dropColumn("bpjs_poli_code"));
        Schema::table("users", fn(Blueprint $t) => $t->dropColumn("bpjs_doctor_code"));
        Schema::dropIfExists("bpjs_logs");
        Schema::dropIfExists("bpjs_settings");
    }
};
