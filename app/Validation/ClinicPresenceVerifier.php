<?php

namespace App\Validation;

use App\Support\CurrentClinic;
use App\Support\Tenancy;
use Illuminate\Validation\DatabasePresenceVerifier;

/**
 * Membuat aturan validasi exists/unique otomatis per klinik.
 *
 * "exists:departments,id" hanya lolos untuk poli milik klinik aktif, dan
 * "unique:patients,nik" hanya bentrok dengan pasien di klinik yang sama.
 * Berlaku juga untuk Rule::exists()/Rule::unique(). Email user tetap unik
 * global karena login tidak memakai kode klinik.
 */
class ClinicPresenceVerifier extends DatabasePresenceVerifier
{
    public function getCount($collection, $column, $value, $excludeId = null, $idColumn = null, array $extra = [])
    {
        return parent::getCount($collection, $column, $value, $excludeId, $idColumn, $this->scope($collection, $column, $extra));
    }

    public function getMultiCount($collection, $column, array $values, array $extra = [])
    {
        return parent::getMultiCount($collection, $column, $values, $this->scope($collection, $column, $extra));
    }

    private function scope(string $collection, string $column, array $extra): array
    {
        $clinicId = CurrentClinic::id();
        $table = str_contains($collection, ".") ? substr($collection, strrpos($collection, ".") + 1) : $collection;

        if (!$clinicId || !in_array($table, Tenancy::scopedTables(), true)) {
            return $extra;
        }
        if ($table === "users" && $column === "email") {
            return $extra;
        }

        return $extra + ["clinic_id" => (string) $clinicId];
    }
}
