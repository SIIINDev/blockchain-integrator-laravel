<?php

namespace App\Providers;

use App\Services\EthRpcClientFactory;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // H6: Register factory as singleton for DI (enables mocking in tests)
        $this->app->singleton(EthRpcClientFactory::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
