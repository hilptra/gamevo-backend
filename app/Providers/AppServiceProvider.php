<?php

namespace App\Providers;

use App\Services\TopUp\TopUpProviderInterface;
use App\Services\TopUp\TopUpProviderManager;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(TopUpProviderManager::class);

        $this->app->bind(TopUpProviderInterface::class, function ($app): TopUpProviderInterface {
            return $app->make(TopUpProviderManager::class)->resolve();
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureHttpsUrlScheme();

        ResetPassword::createUrlUsing(function ($user, string $token) {
            return config('app.frontend_url').'/reset-password?token='.$token.'&email='.urlencode($user->email);
        });

        VerifyEmail::createUrlUsing(function (object $notifiable): string {
            $expireMinutes = max(1, (int) config('auth.verification.expire', 60));
            $id = (string) $notifiable->getKey();
            $hash = sha1($notifiable->getEmailForVerification());

            $backendSignedUrl = URL::temporarySignedRoute(
                'verification.verify',
                now()->addMinutes($expireMinutes),
                [
                    'id' => $id,
                    'hash' => $hash,
                ]
            );

            $queryParams = [];
            $queryString = parse_url($backendSignedUrl, PHP_URL_QUERY);
            if (is_string($queryString)) {
                parse_str($queryString, $queryParams);
            }

            $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:3000'), '/');

            return $frontendBase.'/verify-email?'.http_build_query([
                'id' => $id,
                'hash' => $hash,
                'expires' => isset($queryParams['expires']) ? (string) $queryParams['expires'] : '',
                'signature' => isset($queryParams['signature']) ? (string) $queryParams['signature'] : '',
            ], '', '&', PHP_QUERY_RFC3986);
        });

        $this->configureRateLimiting();
    }

    private function configureHttpsUrlScheme(): void
    {
        $appUrl = trim((string) config('app.url', ''));

        if (strtolower((string) parse_url($appUrl, PHP_URL_SCHEME)) === 'https') {
            URL::forceScheme('https');
        }
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('register', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        RateLimiter::for('orders', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('payments', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('validate-account', function (Request $request) {
            return Limit::perMinute(20)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('webhooks', function (Request $request) {
            return Limit::perMinute(120)->by($request->ip());
        });

        RateLimiter::for('catalog', function (Request $request) {
            return Limit::perMinute(60)->by($request->ip());
        });

        RateLimiter::for('admin', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('profile', function (Request $request) {
            return Limit::perMinute(30)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('profile-password', function (Request $request) {
            return Limit::perMinute(6)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('email-verification', function (Request $request) {
            return Limit::perMinute(3)->by((string) ($request->user()?->id ?: $request->ip()));
        });
    }
}
