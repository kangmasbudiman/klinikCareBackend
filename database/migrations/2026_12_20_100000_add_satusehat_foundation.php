<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fondasi integrasi SATUSEHAT (Kemenkes): kredensial per klinik,
 * ID IHS dokter, Location per poli, dan log setiap panggilan API.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create("satusehat_settings", function (Blueprint $table) {
            $table->id();
            $table->foreignId("clinic_id")->unique()->constrained("clinics")->restrictOnDelete();
            $table->string("environment", 20)->default("sandbox"); // sandbox | production
            $table->string("client_id")->nullable();
            $table->text("client_secret")->nullable(); // terenkripsi (cast encrypted)
            $table->string("organization_id")->nullable();
            $table->boolean("is_enabled")->default(false);
            $table->timestamp("last_tested_at")->nullable();
            $table->boolean("last_test_ok")->nullable();
            $table->string("last_test_message", 500)->nullable();
            $table->timestamps();
        });

        Schema::create("satusehat_logs", function (Blueprint $table) {
            $table->id();
            $table->foreignId("clinic_id")->constrained("clinics")->restrictOnDelete();
            $table->string("resource_type", 50); // Patient, Practitioner, Location, Organization, Token
            $table->string("action", 30); // lookup, create, update, test, token
            $table->nullableMorphs("subject"); // data lokal terkait (pasien, dokter, poli)
            $table->string("http_method", 10);
            $table->string("url", 500);
            $table->unsignedSmallInteger("status_code")->nullable();
            $table->boolean("success");
            $table->text("error_message")->nullable();
            $table->json("request_body")->nullable();
            $table->json("response_body")->nullable();
            $table->unsignedInteger("duration_ms")->nullable();
            $table->timestamp("created_at")->nullable();
            $table->index(["clinic_id", "created_at"]);
        });

        Schema::table("users", function (Blueprint $table) {
            $table->string("nik", 16)->nullable()->after("phone");
            $table->string("satusehat_practitioner_id", 64)->nullable()->after("nik");
        });

        Schema::table("departments", function (Blueprint $table) {
            $table->string("satusehat_location_id", 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table("departments", fn(Blueprint $t) => $t->dropColumn("satusehat_location_id"));
        Schema::table("users", fn(Blueprint $t) => $t->dropColumn(["nik", "satusehat_practitioner_id"]));
        Schema::dropIfExists("satusehat_logs");
        Schema::dropIfExists("satusehat_settings");
    }
};
