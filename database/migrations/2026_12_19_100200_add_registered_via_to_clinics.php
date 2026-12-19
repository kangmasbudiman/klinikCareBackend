<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table("clinics", function (Blueprint $table) {
            // platform = didaftarkan pemilik aplikasi, self_signup = daftar sendiri (trial)
            $table->string("registered_via", 20)->default("platform")->after("plan");
        });
    }

    public function down(): void
    {
        Schema::table("clinics", function (Blueprint $table) {
            $table->dropColumn("registered_via");
        });
    }
};
