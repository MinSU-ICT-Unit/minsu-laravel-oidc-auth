<?php

namespace Minsu\LaravelOidcAuth;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class OidcAuthServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        // Merge package config with application config
        $this->mergeConfigFrom(
            __DIR__.'/config/oidc-auth.php',
            'oidc-auth'
        );

        // Register the OIDC service as a singleton
        $this->app->singleton(\Minsu\LaravelOidcAuth\Services\OidcService::class);
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        // Publish config file
        $this->publishes([
            __DIR__.'/config/oidc-auth.php' => config_path('oidc-auth.php'),
        ], 'oidc-auth-config');

        // Publish migrations
        $this->publishes([
            __DIR__.'/database/migrations' => database_path('migrations'),
        ], 'oidc-auth-migrations');

        // Load routes if not disabled
        if (config('oidc-auth.enable_routes', true)) {
            $this->loadRoutes();
        }
    }

    /**
     * Load package routes.
     */
    protected function loadRoutes(): void
    {
        $middleware = config('oidc-auth.middleware', ['web']);
        $prefix = config('oidc-auth.route_prefix', 'oidc');

        Route::middleware($middleware)
            ->prefix($prefix)
            ->group(function () {
                Route::get('/', [\Minsu\LaravelOidcAuth\Http\Controllers\Auth\OidcController::class, 'redirect'])
                    ->name('oidc.redirect');
                
                Route::get('/callback', [\Minsu\LaravelOidcAuth\Http\Controllers\Auth\OidcController::class, 'callback'])
                    ->name('oidc.callback');
                
                Route::post('/logout', [\Minsu\LaravelOidcAuth\Http\Controllers\Auth\OidcController::class, 'logout'])
                    ->name('oidc.logout');
                
                Route::get('/refresh', [\Minsu\LaravelOidcAuth\Http\Controllers\Auth\OidcController::class, 'refresh'])
                    ->name('oidc.refresh');
            });
    }
}