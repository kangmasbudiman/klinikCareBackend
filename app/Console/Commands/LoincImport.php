<?php

namespace App\Console\Commands;

use App\Models\LoincCode;
use Illuminate\Console\Command;

/**
 * Impor master LOINC dari CSV (mis. template LOINC Laboratorium/Radiologi Kemenkes
 * yang disimpan ulang sebagai CSV). Kolom: code, display, name_id (opsional), category (opsional).
 */
class LoincImport extends Command
{
    protected $signature = "loinc:import {file : Path CSV} {--category=laboratorium : Kategori bila kolom category kosong}";

    protected $description = "Impor/perbarui master kode LOINC dari file CSV";

    public function handle(): int
    {
        $path = $this->argument("file");
        if (!is_readable($path)) {
            $this->error("File tidak bisa dibaca: {$path}");
            return self::FAILURE;
        }
        $default = $this->option("category");
        if (!array_key_exists($default, LoincCode::CATEGORIES)) {
            $this->error("Kategori harus laboratorium atau radiologi.");
            return self::FAILURE;
        }

        $handle = fopen($path, "r");
        $first = fgets($handle);
        $delimiter = substr_count($first, ";") > substr_count($first, ",") ? ";" : ",";
        $headers = array_map(fn ($h) => strtolower(trim($h, " \t\n\r\0\x0B\"\xEF\xBB\xBF")), str_getcsv($first, $delimiter));
        $col = fn (array $names) => collect($names)->map(fn ($n) => array_search($n, $headers, true))->first(fn ($i) => $i !== false);
        $iCode = $col(["code", "loinc_code", "kode", "kode loinc", "loinc"]);
        $iDisplay = $col(["display", "long_common_name", "display name", "nama loinc"]);
        $iName = $col(["name_id", "nama", "nama pemeriksaan"]);
        $iCat = $col(["category", "kategori"]);
        if ($iCode === null || $iDisplay === null) {
            $this->error("Kolom wajib tidak ditemukan. Butuh header 'code' dan 'display'. Ditemukan: " . implode(", ", $headers));
            return self::FAILURE;
        }

        $saved = 0;
        $skipped = 0;
        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            $code = trim($row[$iCode] ?? "");
            $display = trim($row[$iDisplay] ?? "");
            if (!preg_match('/^\d{1,7}-\d$/', $code) || $display === "") {
                $skipped++;
                continue;
            }
            $category = strtolower(trim($iCat !== null ? ($row[$iCat] ?? "") : ""));
            LoincCode::updateOrCreate(["code" => $code], [
                "display" => mb_substr($display, 0, 255),
                "name_id" => $iName !== null && trim($row[$iName] ?? "") !== "" ? mb_substr(trim($row[$iName]), 0, 255) : null,
                "category" => array_key_exists($category, LoincCode::CATEGORIES) ? $category : $default,
                "is_active" => true,
            ]);
            $saved++;
        }
        fclose($handle);

        $this->info("{$saved} kode LOINC disimpan, {$skipped} baris dilewati.");
        return self::SUCCESS;
    }
}
