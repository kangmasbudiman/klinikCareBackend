<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Resep kini menautkan obat ke master (medicine_id) agar stok bisa dipotong
 * saat obat diserahkan. Data lama ditautkan berdasarkan nama obat yang sama
 * di klinik yang sama.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table("prescription_items", function (Blueprint $table) {
            $table->foreignId("medicine_id")->nullable()->after("prescription_id")
                ->constrained("medicines")->nullOnDelete();
        });

        $rows = DB::table("prescription_items as pi")
            ->join("medicines as m", function ($j) {
                $j->on("m.name", "=", "pi.medicine_name")->on("m.clinic_id", "=", "pi.clinic_id");
            })
            ->whereNull("pi.medicine_id")
            ->get(["pi.id", "m.id as medicine_id"]);

        foreach ($rows as $row) {
            DB::table("prescription_items")->where("id", $row->id)->update(["medicine_id" => $row->medicine_id]);
        }
    }

    public function down(): void
    {
        Schema::table("prescription_items", function (Blueprint $table) {
            $table->dropConstrainedForeignId("medicine_id");
        });
    }
};
