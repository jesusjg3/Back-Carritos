<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

use App\Models\User;
use App\Observers\UserObserver;
use App\Models\Trip;
use App\Observers\TripObserver;
use App\Models\Destination;
use App\Observers\DestinationObserver;
use App\Observers\ComplaintObserver;
use App\Models\Complaint;

class AppServiceProvider extends ServiceProvider
{
    private const LOGIN_ATTEMPTS_PER_MINUTE = 5;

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
        User::observe(UserObserver::class);
        Trip::observe(TripObserver::class);
        Destination::observe(DestinationObserver::class);
        Complaint::observe(ComplaintObserver::class);

        // Keyed by email and IP: users behind the same campus NAT must not lock each other out.
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(self::LOGIN_ATTEMPTS_PER_MINUTE)
            ->by(strtolower((string) $request->input('email')) . '|' . $request->ip()));
    }
}


