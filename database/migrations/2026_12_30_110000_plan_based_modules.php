<?php

use App\Models\Clinic;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Modul mengikuti paket langganan:
 * - platform_settings: pengaturan global milik admin platform (mis. modul per paket)
 * - clinics.extra_modules: modul tambahan (add-on) di luar paket, diberikan admin platform
 *
 * Klinik yang sudah ada tidak boleh kehilangan modul: modul aktif yang tidak
 * termasuk paketnya dicatat sebagai add-on.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create("platform_settings", function (Blueprint $table) {
            $table->id();
            $table->string("key", 100)->unique();
            $table->json("value")->nullable();
            $table->timestamps();
        });

        Schema::table("clinics", function (Blueprint $table) {
            $table->json("extra_modules")->nullable()->after("modules");
        });

        $all = array_keys(Clinic::MODULES);
        foreach (DB::table("clinics")->get(["id", "plan", "modules"]) as $c) {
            $active = $c->modules === null ? $all : (json_decode($c->modules, true) ?: []);
            $plan = Clinic::DEFAULT_PLAN_MODULES[$c->plan] ?? [];
            $extra = array_values(array_diff($active, $plan));
            if ($extra) {
                DB::table("clinics")->where("id", $c->id)->update(["extra_modules" => json_encode($extra)]);
            }
        }
    }

    public function down(): void
    {
        Schema::table("clinics", function (Blueprint $table) {
            $table->dropColumn("extra_modules");
        });
        Schema::dropIfExists("platform_settings");
    }
};
