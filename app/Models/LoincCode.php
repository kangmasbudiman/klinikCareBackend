<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Kode LOINC global (tidak per klinik), dikelola admin platform. */
class LoincCode extends Model
{
    public const CATEGORIES = [
        "laboratorium" => "Laboratorium",
        "radiologi" => "Radiologi",
    ];

    protected $fillable = ["code", "display", "name_id", "category", "is_active"];

    protected $casts = ["is_active" => "boolean"];
}
