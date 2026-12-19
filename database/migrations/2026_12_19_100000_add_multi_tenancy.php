<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-tenant: satu database, setiap data klinik diberi clinic_id.
 * Data lama dipindahkan ke klinik pertama (KLINIK1).
 */
return new class extends Migration {
    /**
     * Daftar tabel dibekukan saat migrasi ini dibuat. Jangan pakai
     * Tenancy::TABLES di sini: tabel baru yang ditambahkan ke sana kemudian
     * belum ada saat migrasi ini berjalan pada instalasi baru.
     */
    private const TABLES = [
        "clinic_settings",
        "departments",
        "doctor_schedules",
        "services",
        "patients",
        "queues",
        "queue_settings",
        "medical_records",
        "medical_letters",
        "invoices",
        "prescriptions",
        "medicines",
        "medicine_categories",
        "medicine_batches",
        "stock_movements",
        "suppliers",
        "purchase_orders",
        "goods_receipts",
        "roles",
    ];

    private const CHILD_TABLES = [
        "medical_record_diagnoses",
        "medical_record_services",
        "invoice_items",
        "prescription_items",
        "purchase_order_items",
        "goods_receipt_items",
    ];

    /** Index unik global yang menjadi unik per klinik: tabel => [index lama, kolom]. */
    private const UNIQUES = [
        ["departments", "departments_code_unique", ["code"]],
        ["goods_receipts", "goods_receipts_receipt_number_unique", ["receipt_number"]],
        ["invoices", "invoices_invoice_number_unique", ["invoice_number"]],
        ["medical_letters", "medical_letters_letter_number_unique", ["letter_number"]],
        ["medical_records", "medical_records_record_number_unique", ["record_number"]],
        ["medicines", "medicines_code_unique", ["code"]],
        ["patients", "patients_medical_record_number_unique", ["medical_record_number"]],
        ["patients", "patients_nik_unique", ["nik"]],
        ["prescriptions", "prescriptions_prescription_number_unique", ["prescription_number"]],
        ["purchase_orders", "purchase_orders_po_number_unique", ["po_number"]],
        ["queues", "queues_queue_date_queue_code_unique", ["queue_date", "queue_code"]],
        ["roles", "roles_name_unique", ["name"]],
        ["services", "services_code_unique", ["code"]],
        ["stock_movements", "stock_movements_movement_number_unique", ["movement_number"]],
        ["suppliers", "suppliers_code_unique", ["code"]],
    ];

    public function up(): void
    {
        Schema::create("clinics", function (Blueprint $table) {
            $table->id();
            $table->string("code", 30)->unique(); // dipakai di kiosk/aktivasi pasien
            $table->string("name");
            $table->string("plan", 20)->default("trial");
            $table->boolean("is_active")->default(true);
            $table->date("subscription_ends_at")->nullable();
            $table->string("contact_name")->nullable();
            $table->string("contact_phone", 30)->nullable();
            $table->string("contact_email")->nullable();
            $table->text("notes")->nullable();
            $table->timestamps();
        });

        // Klinik pertama untuk data yang sudah ada
        $hasData = DB::table("users")->exists() || DB::table("clinic_settings")->exists();
        $defaultId = null;
        if ($hasData) {
            $name = DB::table("clinic_settings")->value("name") ?? "Klinik Utama";
            $defaultId = DB::table("clinics")->insertGetId([
                "code" => "KLINIK1",
                "name" => $name,
                "plan" => "pro",
                "is_active" => true,
                "created_at" => now(),
                "updated_at" => now(),
            ]);
        }

        foreach ([...self::TABLES, ...self::CHILD_TABLES] as $name) {
            // Tambah kolom → isi data lama → NOT NULL → baru pasang FK
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedBigInteger("clinic_id")->nullable()->after("id");
            });
            if ($defaultId) {
                DB::table($name)->update(["clinic_id" => $defaultId]);
            }
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedBigInteger("clinic_id")->nullable(false)->change();
                $table->foreign("clinic_id")->references("id")->on("clinics")->restrictOnDelete();
            });
        }

        Schema::table("users", function (Blueprint $table) {
            // null = admin platform (pemilik aplikasi), bukan staf/pasien klinik
            $table->foreignId("clinic_id")->nullable()->after("id")
                ->constrained("clinics")->restrictOnDelete();
        });
        if ($defaultId) {
            DB::table("users")->update(["clinic_id" => $defaultId]);
        }

        foreach (self::UNIQUES as [$name, $index, $columns]) {
            Schema::table($name, function (Blueprint $table) use ($index, $columns) {
                $table->dropUnique($index);
                $table->unique(["clinic_id", ...$columns]);
            });
        }

        Schema::table("clinic_settings", function (Blueprint $table) {
            $table->unique("clinic_id");
        });
    }

    public function down(): void
    {
        Schema::table("clinic_settings", fn(Blueprint $t) => $t->dropUnique(["clinic_id"]));

        foreach (self::UNIQUES as [$name, $index, $columns]) {
            Schema::table($name, function (Blueprint $table) use ($index, $columns) {
                $table->dropUnique(["clinic_id", ...$columns]);
                $table->unique($columns, $index);
            });
        }

        foreach (["users", ...self::TABLES, ...self::CHILD_TABLES] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId("clinic_id");
            });
        }

        Schema::dropIfExists("clinics");
    }
};
