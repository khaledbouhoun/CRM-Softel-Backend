<?php

namespace App\Providers;

use App\Listeners\SchedulerLogSubscriber;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Fail loudly on lazy loading / unknown attributes outside production (N+1 guard).
        Model::shouldBeStrict(! $this->app->isProduction());

        RateLimiter::for('crm-api', fn (Request $request) => Limit::perMinute(config('crm.rate_limit_per_minute'))
            ->by($request->user() ? 'employee:'.$request->user()->getAuthIdentifier() : $request->ip()));

        // Employee sign-in: per address+e-mail, plus a wider per-address cap against spraying.
        RateLimiter::for('crm-login', fn (Request $request) => [
            Limit::perMinute(config('crm.auth.login_attempts_per_minute'))->by($request->ip().'|'.mb_strtolower((string) $request->input('email'))),
            Limit::perMinute(30)->by('login-ip:'.$request->ip()),
        ]);
        // Code submission: each code also locks after 5 wrong tries.
        RateLimiter::for('crm-reset-submit', fn (Request $request) => Limit::perMinute(10)->by($request->ip().'|'.mb_strtolower((string) $request->input('email'))));
        RateLimiter::for('crm-password-reset', fn (Request $request) => [
            Limit::perMinute(3)->by($request->ip().'|'.mb_strtolower((string) $request->input('email'))),
            Limit::perHour(30)->by('reset-ip:'.$request->ip()),
        ]);

        RateLimiter::for('portal-api', fn (Request $request) => Limit::perMinute(config('crm.portal.rate_limit_per_minute'))->by($request->ip()));
        RateLimiter::for('portal-login', fn (Request $request) => Limit::perMinute(config('crm.portal.login_attempts_per_minute'))->by($request->ip().'|'.strtolower((string) $request->input('email'))));

        Event::subscribe(SchedulerLogSubscriber::class);

        // Numeric ids only: /prospects/abc is a 404, not a database error.
        foreach (['prospect', 'followUp', 'product', 'salesStage', 'lossReason', 'appointment', 'series', 'trial', 'intervention', 'portalRequest', 'newsPost'] as $parameter) {
            Route::pattern($parameter, '[0-9]+');
        }
    }
}
