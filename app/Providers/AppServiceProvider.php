<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use TendrilMesh\Node\Bootstrap;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The node kernel is expensive to build (opens SQLite, loads site
        // definitions) — share one instance per process.
        $this->app->singleton(Bootstrap::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
