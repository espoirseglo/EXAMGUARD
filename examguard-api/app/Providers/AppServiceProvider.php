<?php

namespace App\Providers;

use App\Auth\SanctumTokenGuard;
use App\Models\PersonalAccessToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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
        Auth::extend('sanctum', function ($app, $name, array $config) {
            $guard = new SanctumTokenGuard(function (Request $request) {
                $bearerToken = $request->bearerToken();

                if (! $bearerToken) {
                    return null;
                }

                $accessToken = PersonalAccessToken::findToken($bearerToken);

                if (! $accessToken) {
                    return null;
                }

                if ($accessToken->expires_at && $accessToken->expires_at->isPast()) {
                    return null;
                }

                $tokenable = $accessToken->tokenable;

                if (! $tokenable) {
                    return null;
                }

                $accessToken->forceFill(['last_used_at' => now()])->save();

                return $tokenable->withAccessToken($accessToken);
            }, $app['request'], Auth::createUserProvider($config['provider'] ?? null));

            $app->refresh('request', $guard, 'setRequest');

            return $guard;
        });
    }
}
