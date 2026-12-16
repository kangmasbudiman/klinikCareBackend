<?php

namespace App\Providers;

use App\Models\Queue;
use App\Observers\QueueObserver;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Queue::observe(QueueObserver::class);
    }
}
