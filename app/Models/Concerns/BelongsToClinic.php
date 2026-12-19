<?php

namespace App\Models\Concerns;

use App\Models\Clinic;
use App\Models\Scopes\ClinicScope;
use App\Support\CurrentClinic;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Model data klinik: semua query otomatis difilter ke klinik aktif,
 * dan record baru otomatis diberi clinic_id klinik aktif.
 */
trait BelongsToClinic
{
    public static function bootBelongsToClinic(): void
    {
        static::addGlobalScope(new ClinicScope());

        static::creating(function ($model) {
            if (empty($model->clinic_id) && ($clinicId = CurrentClinic::id())) {
                $model->clinic_id = $clinicId;
            }
        });
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }
}
