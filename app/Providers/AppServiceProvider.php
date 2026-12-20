<?php

namespace App\Providers;

use App\Models\Queue;
use App\Observers\QueueObserver;
use App\Models\ClinicSetting;
use App\Support\ClinicTimezone;
use App\Support\CurrentClinic;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use App\Validation\ClinicPresenceVerifier;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Klinik aktif: satu per request (scoped = di-reset per request/job
        // pada Octane dan queue worker).
        $this->app->scoped(CurrentClinic::class);

        // exists/unique otomatis per klinik
        $this->app->extend(
            "validation.presence",
            fn($verifier, $app) => new ClinicPresenceVerifier($app["db"]),
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Queue::observe(QueueObserver::class);

        // Zona waktu klinik: koneksi DB baru mulai dari UTC → samakan lagi;
        // tiap job di worker mulai tanpa klinik (CurrentClinic di-reset).
        Event::listen(ConnectionEstablished::class, fn() => ClinicTimezone::connectionReset());
        Event::listen(JobProcessing::class, fn() => ClinicTimezone::apply(null));
        ClinicSetting::saved(fn(ClinicSetting $s) => ClinicTimezone::forget($s->clinic_id));
    }
}
