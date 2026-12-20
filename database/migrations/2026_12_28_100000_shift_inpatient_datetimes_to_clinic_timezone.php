<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Kolom DATETIME rawat inap dulu terisi jam UTC. Sekarang aplikasi memakai
 * zona waktu klinik (App\Support\ClinicTimezone), jadi data lama digeser
 * ke jam dinding klinik masing-masing. Kolom TIMESTAMP tidak perlu: MySQL
 * mengonversinya sendiri.
 */
return new class extends Migration {
    private const COLUMNS = [
        "admissions" => ["admitted_at", "discharged_at"],
        "admission_stays" => ["started_at", "ended_at"],
        "admission_notes" => ["noted_at"],
        "admission_charges" => ["charged_at"],
    ];

    public function up(): void
    {
        $this->shift(fn(string $v, string $tz) => Carbon::parse($v, "UTC")->setTimezone($tz));
    }

    public function down(): void
    {
        $this->shift(fn(string $v, string $tz) => Carbon::parse($v, $tz)->setTimezone("UTC"));
    }

    private function shift(callable $convert): void
    {
        $zones = DB::table("clinic_settings")->pluck("timezone", "clinic_id");

        foreach (self::COLUMNS as $table => $columns) {
            DB::table($table)->orderBy("id")->each(function ($row) use ($table, $columns, $zones, $convert) {
                $tz = $zones[$row->clinic_id] ?? null;
                $tz = $tz && in_array($tz, timezone_identifiers_list(), true) ? $tz : "Asia/Jakarta";
                $changes = [];
                foreach ($columns as $col) {
                    if ($row->$col) {
                        $changes[$col] = $convert($row->$col, $tz)->format("Y-m-d H:i:s");
                    }
                }
                if ($changes) {
                    DB::table($table)->where("id", $row->id)->update($changes);
                }
            });
        }
    }
};
