<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Link a patient record to the login account (role "pasien") used in the
     * mobile app. One account per patient, one patient per account.
     */
    public function up(): void
    {
        Schema::table("patients", function (Blueprint $table) {
            $table
                ->foreignId("user_id")
                ->nullable()
                ->unique()
                ->after("id")
                ->constrained("users")
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table("patients", function (Blueprint $table) {
            $table->dropConstrainedForeignId("user_id");
        });
    }
};
