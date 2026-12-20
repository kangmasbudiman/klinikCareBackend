<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Modul rawat inap: kamar & bed, episode rawat inap (admission), riwayat
 * kamar (untuk tagihan per malam), catatan visite/CPPT, dan biaya tindakan.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create("inpatient_rooms", function (Blueprint $table) {
            $table->id();
            $table->foreignId("clinic_id")->constrained()->cascadeOnDelete();
            $table->string("code", 20);
            $table->string("name");
            $table->string("room_class", 20); // vip | kelas_1 | kelas_2 | kelas_3 | isolasi | khusus
            $table->decimal("daily_rate", 12, 2)->default(0);
            $table->text("description")->nullable();
            $table->boolean("is_active")->default(true);
            $table->timestamps();

            $table->unique(["clinic_id", "code"]);
        });

        Schema::create("inpatient_beds", function (Blueprint $table) {
            $table->id();
            $table->foreignId("clinic_id")->constrained()->cascadeOnDelete();
            $table->foreignId("inpatient_room_id")->constrained()->cascadeOnDelete();
            $table->string("code", 20);
            $table->string("status", 20)->default("available"); // available | occupied | cleaning | maintenance
            $table->timestamps();

            $table->unique(["inpatient_room_id", "code"]);
        });

        Schema::create("admissions", function (Blueprint $table) {
            $table->id();
            $table->foreignId("clinic_id")->constrained()->cascadeOnDelete();
            $table->string("admission_number", 30);
            $table->foreignId("patient_id")->constrained();
            $table->foreignId("medical_record_id")->nullable()->constrained()->nullOnDelete();
            $table->foreignId("doctor_id")->constrained("users");
            $table->foreignId("inpatient_bed_id")->nullable()->constrained()->nullOnDelete();
            $table->dateTime("admitted_at");
            $table->dateTime("discharged_at")->nullable();
            $table->string("status", 20)->default("active"); // active | discharged | cancelled
            $table->text("admission_diagnosis");
            $table->text("admission_notes")->nullable();
            $table->string("discharge_type", 20)->nullable(); // sembuh | membaik | rujuk | aps | meninggal
            $table->text("discharge_diagnosis")->nullable();
            $table->text("discharge_notes")->nullable();
            $table->foreignId("created_by")->nullable()->constrained("users")->nullOnDelete();
            $table->foreignId("discharged_by")->nullable()->constrained("users")->nullOnDelete();
            $table->timestamps();

            $table->unique(["clinic_id", "admission_number"]);
            $table->index(["clinic_id", "status"]);
        });

        Schema::create("admission_stays", function (Blueprint $table) {
            $table->id();
            $table->foreignId("clinic_id")->constrained()->cascadeOnDelete();
            $table->foreignId("admission_id")->constrained()->cascadeOnDelete();
            $table->foreignId("inpatient_bed_id")->nullable()->constrained()->nullOnDelete();
            // Salinan saat menginap, agar tagihan tidak berubah bila tarif kamar diubah
            $table->string("room_name");
            $table->string("room_class", 20);
            $table->string("bed_code", 20);
            $table->decimal("daily_rate", 12, 2);
            $table->dateTime("started_at");
            $table->dateTime("ended_at")->nullable();
            $table->timestamps();
        });

        Schema::create("admission_notes", function (Blueprint $table) {
            $table->id();
            $table->foreignId("clinic_id")->constrained()->cascadeOnDelete();
            $table->foreignId("admission_id")->constrained()->cascadeOnDelete();
            $table->foreignId("user_id")->nullable()->constrained()->nullOnDelete();
            $table->string("author_role", 20)->nullable();
            $table->dateTime("noted_at");
            $table->text("subjective")->nullable();
            $table->text("objective")->nullable();
            $table->text("assessment")->nullable();
            $table->text("plan")->nullable();
            $table->unsignedSmallInteger("blood_pressure_systolic")->nullable();
            $table->unsignedSmallInteger("blood_pressure_diastolic")->nullable();
            $table->unsignedSmallInteger("heart_rate")->nullable();
            $table->unsignedSmallInteger("respiratory_rate")->nullable();
            $table->decimal("temperature", 4, 1)->nullable();
            $table->unsignedTinyInteger("oxygen_saturation")->nullable();
            $table->timestamps();
        });

        Schema::create("admission_charges", function (Blueprint $table) {
            $table->id();
            $table->foreignId("clinic_id")->constrained()->cascadeOnDelete();
            $table->foreignId("admission_id")->constrained()->cascadeOnDelete();
            $table->string("item_type", 20); // service | medicine | other
            $table->foreignId("service_id")->nullable()->constrained()->nullOnDelete();
            $table->foreignId("medicine_id")->nullable()->constrained()->nullOnDelete();
            $table->string("item_name");
            $table->unsignedInteger("quantity")->default(1);
            $table->decimal("unit_price", 12, 2)->default(0);
            $table->decimal("total_price", 12, 2)->default(0);
            $table->dateTime("charged_at");
            $table->foreignId("user_id")->nullable()->constrained()->nullOnDelete();
            $table->text("notes")->nullable();
            $table->timestamps();
        });

        // Tagihan rawat inap tidak berasal dari kunjungan rawat jalan
        Schema::table("invoices", function (Blueprint $table) {
            $table->foreignId("medical_record_id")->nullable()->change();
            $table->foreignId("admission_id")->nullable()->after("medical_record_id")
                ->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table("invoices", function (Blueprint $table) {
            $table->dropConstrainedForeignId("admission_id");
        });
        Schema::dropIfExists("admission_charges");
        Schema::dropIfExists("admission_notes");
        Schema::dropIfExists("admission_stays");
        Schema::dropIfExists("admissions");
        Schema::dropIfExists("inpatient_beds");
        Schema::dropIfExists("inpatient_rooms");
    }
};
