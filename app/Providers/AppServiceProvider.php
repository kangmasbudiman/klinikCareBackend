<?php

namespace App\Providers;

use App\Models\Queue;
use App\Observers\QueueObserver;
use App\Support\CurrentClinic;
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
    }
}
