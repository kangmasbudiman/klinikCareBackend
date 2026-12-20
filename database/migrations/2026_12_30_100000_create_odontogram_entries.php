<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Odontogram: catatan kondisi/tindakan per gigi (nomor FDI) dan per permukaan.
 * Disimpan sebagai riwayat; kondisi terkini = catatan terakhir per gigi/permukaan.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create("odontogram_entries", function (Blueprint $table) {
            $table->id();
            $table->foreignId("clinic_id")->constrained("clinics")->restrictOnDelete();
            $table->foreignId("patient_id")->constrained("patients")->cascadeOnDelete();
            $table->foreignId("medical_record_id")->nullable()->constrained("medical_records")->nullOnDelete();
            $table->unsignedTinyInteger("tooth"); // FDI: 11-48 permanen, 51-85 susu
            $table->json("surfaces")->nullable(); // ["O","M","D","B","L"]; null = seluruh gigi
            $table->string("condition", 30);
            $table->string("treatment", 150)->nullable(); // tindakan yang dilakukan
            $table->string("notes", 500)->nullable();
            $table->foreignId("created_by")->nullable()->constrained("users")->nullOnDelete();
            $table->timestamps();

            $table->index(["clinic_id", "patient_id", "tooth"]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists("odontogram_entries");
    }
};
