<?php

namespace App\Models\Scopes;

use App\Support\CurrentClinic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class ClinicScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if ($clinicId = CurrentClinic::id()) {
            $builder->where($model->qualifyColumn("clinic_id"), $clinicId);
        }
    }
}
