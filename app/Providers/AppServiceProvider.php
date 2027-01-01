<?php

namespace App\Providers;

use App\Models\User;
use App\Models\Plan;
use App\Observers\UserObserver;
use App\Observers\PlanObserver;
use App\Providers\AssetServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(\App\Services\WebhookService::class);
        
        // Register our AssetServiceProvider
        $this->app->register(AssetServiceProvider::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Register the UserObserver
        User::observe(UserObserver::class);
        
        // Register the PlanObserver
        Plan::observe(PlanObserver::class);

        // Named rate limiters. A bare `throttle:5,1` uses one counter per IP for the whole app,
        // so a small limit on one form would also throttle every other endpoint for that IP.
        RateLimiter::for('public', fn (Request $r) => Limit::perMinute(120)->by($r->ip()));
        RateLimiter::for('public-form', fn (Request $r) => Limit::perMinute(10)->by($r->ip()));
        // candidate pre-boarding portal: a joiner uploads several documents in a row; still capped per link + IP
        RateLimiter::for('onboarding-portal', fn (Request $r) => Limit::perMinute(40)->by(hash('sha256', (string) $r->route('token')) . '|' . $r->ip()));
        // Phase 2: the sign-in identifier may be `login` (email / employee ID / mobile) or the older `email`
        RateLimiter::for('auth-login', fn (Request $r) => Limit::perMinute(20)->by(strtolower((string) ($r->input('login') ?? $r->input('email'))) . '|' . $r->ip()));
        // generous per IP: a whole office often shares one public IP; per-number limits live in LoginOtp
        RateLimiter::for('auth-otp', fn (Request $r) => Limit::perMinute(60)->by($r->ip()));
        RateLimiter::for('auth-register', fn (Request $r) => Limit::perMinute(10)->by($r->ip()));
        RateLimiter::for('auth-password', fn (Request $r) => Limit::perMinute(6)->by(strtolower((string) $r->input('email')) . '|' . $r->ip()));
        RateLimiter::for('ai', fn (Request $r) => Limit::perMinute(30)->by(optional($r->user())->id ?: $r->ip()));
        RateLimiter::for('billing', fn (Request $r) => Limit::perMinute(10)->by(optional($r->user())->id ?: $r->ip()));

        // Configure dynamic storage disks
        try {
            \App\Services\DynamicStorageService::configureDynamicDisks();
        } catch (\Exception $e) {
            // Silently fail during migrations or when database is not ready
        }
    }
}