<?php

namespace Database\Seeders;

use App\Models\LoincCode;
use Illuminate\Database\Seeder;

/**
 * Pemeriksaan penunjang yang paling umum di klinik pratama. Daftar lengkap
 * bisa diimpor dari template LOINC Kemenkes: `php artisan loinc:import file.csv`.
 */
class LoincCodeSeeder extends Seeder
{
    public const CODES = [
        // [code, display LOINC, nama Indonesia, kategori]
        ["58410-2", "CBC panel - Blood by Automated count", "Darah lengkap (hematologi rutin)", "laboratorium"],
        ["57021-8", "CBC W Auto Differential panel - Blood", "Darah lengkap + hitung jenis", "laboratorium"],
        ["718-7", "Hemoglobin [Mass/volume] in Blood", "Hemoglobin (Hb)", "laboratorium"],
        ["4544-3", "Hematocrit [Volume Fraction] of Blood by Automated count", "Hematokrit", "laboratorium"],
        ["6690-2", "Leukocytes [#/volume] in Blood by Automated count", "Leukosit", "laboratorium"],
        ["789-8", "Erythrocytes [#/volume] in Blood by Automated count", "Eritrosit", "laboratorium"],
        ["777-3", "Platelets [#/volume] in Blood by Automated count", "Trombosit", "laboratorium"],
        ["4537-7", "Erythrocyte sedimentation rate by Westergren method", "Laju endap darah (LED)", "laboratorium"],
        ["883-9", "ABO group [Type] in Blood", "Golongan darah ABO", "laboratorium"],
        ["10331-7", "Rh [Type] in Blood", "Rhesus", "laboratorium"],
        ["2345-7", "Glucose [Mass/volume] in Serum or Plasma", "Gula darah sewaktu (serum)", "laboratorium"],
        ["1558-6", "Fasting glucose [Mass/volume] in Serum or Plasma", "Gula darah puasa", "laboratorium"],
        ["41653-7", "Glucose [Mass/volume] in Capillary blood by Glucometer", "Gula darah kapiler (glukometer)", "laboratorium"],
        ["4548-4", "Hemoglobin A1c/Hemoglobin.total in Blood", "HbA1c", "laboratorium"],
        ["2093-3", "Cholesterol [Mass/volume] in Serum or Plasma", "Kolesterol total", "laboratorium"],
        ["2085-9", "Cholesterol in HDL [Mass/volume] in Serum or Plasma", "Kolesterol HDL", "laboratorium"],
        ["13457-7", "Cholesterol in LDL [Mass/volume] in Serum or Plasma by calculation", "Kolesterol LDL (hitung)", "laboratorium"],
        ["2571-8", "Triglyceride [Mass/volume] in Serum or Plasma", "Trigliserida", "laboratorium"],
        ["24331-1", "Lipid 1996 panel - Serum or Plasma", "Profil lipid", "laboratorium"],
        ["3084-1", "Urate [Mass/volume] in Serum or Plasma", "Asam urat", "laboratorium"],
        ["2160-0", "Creatinine [Mass/volume] in Serum or Plasma", "Kreatinin", "laboratorium"],
        ["3094-0", "Urea nitrogen [Mass/volume] in Serum or Plasma", "Ureum (BUN)", "laboratorium"],
        ["1742-6", "Alanine aminotransferase [Enzymatic activity/volume] in Serum or Plasma", "SGPT (ALT)", "laboratorium"],
        ["1920-8", "Aspartate aminotransferase [Enzymatic activity/volume] in Serum or Plasma", "SGOT (AST)", "laboratorium"],
        ["24356-8", "Urinalysis complete panel - Urine", "Urinalisis lengkap", "laboratorium"],
        ["24357-6", "Urinalysis macro (dipstick) panel - Urine", "Urin dipstik", "laboratorium"],
        ["2106-3", "Choriogonadotropin (pregnancy test) [Presence] in Urine", "Tes kehamilan (urin)", "laboratorium"],
        ["5195-3", "Hepatitis B virus surface Ag [Presence] in Serum", "HBsAg", "laboratorium"],
        ["75622-1", "HIV 1+2 Ab+HIV1 p24 Ag [Presence] in Serum or Plasma by Immunoassay", "Tes HIV", "laboratorium"],
        ["5292-8", "Reagin Ab [Presence] in Serum by VDRL", "VDRL (sifilis)", "laboratorium"],
        ["36643-5", "XR Chest 2 Views", "Rontgen dada (thorax) 2 posisi", "radiologi"],
        ["36554-4", "XR Chest Single view", "Rontgen dada (thorax) 1 posisi", "radiologi"],
        ["24558-9", "US Abdomen", "USG abdomen", "radiologi"],
        ["11525-3", "US Pelvis Fetus for pregnancy", "USG kehamilan / kandungan (obstetri)", "radiologi"],
        ["11524-6", "EKG study", "Elektrokardiogram (EKG)", "radiologi"],
    ];

    public function run(): void
    {
        foreach (self::CODES as [$code, $display, $nameId, $category]) {
            LoincCode::updateOrCreate(
                ["code" => $code],
                ["display" => $display, "name_id" => $nameId, "category" => $category, "is_active" => true],
            );
        }
    }
}
