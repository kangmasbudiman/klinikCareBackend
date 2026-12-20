<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pesanan perpanjangan/pembelian paket oleh klinik (transfer manual):
 * klinik membuat tagihan → upload bukti → admin platform konfirmasi.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create("subscription_orders", function (Blueprint $table) {
            $table->id();
            $table->foreignId("clinic_id")->constrained()->cascadeOnDelete();
            $table->string("order_number", 30)->unique();
            $table->string("plan", 20);
            $table->unsignedTinyInteger("months");
            $table->unsignedInteger("amount");
            // pending_payment → awaiting_confirmation → paid | rejected; atau cancelled
            $table->string("status", 30)->default("pending_payment");
            $table->string("proof_path")->nullable();
            $table->string("payer_name", 120)->nullable();
            $table->string("payer_bank", 60)->nullable();
            $table->date("transfer_date")->nullable();
            $table->string("notes", 500)->nullable();
            $table->string("admin_note", 500)->nullable();
            $table->foreignId("created_by")->nullable()->constrained("users")->nullOnDelete();
            $table->foreignId("confirmed_by")->nullable()->constrained("users")->nullOnDelete();
            $table->timestamp("submitted_at")->nullable();
            $table->timestamp("decided_at")->nullable();
            $table->date("period_start")->nullable();
            $table->date("period_end")->nullable();
            $table->timestamps();

            $table->index(["clinic_id", "status"]);
            $table->index("status");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists("subscription_orders");
    }
};
