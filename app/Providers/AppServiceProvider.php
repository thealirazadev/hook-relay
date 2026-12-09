<?php

namespace App\Providers;

use App\Security\HostResolver;
use App\Security\SystemHostResolver;
use App\Support\Providers\ProviderResolver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Events\ModelsPruned;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(HostResolver::class, SystemHostResolver::class);

        $this->app->bind(ProviderResolver::class, fn () => new ProviderResolver(
            (bool) config('hook_relay.generic_require_signed_timestamp'),
            (int) config('hook_relay.generic_timestamp_tolerance_seconds'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(ModelsPruned::class, function (ModelsPruned $event) {
            Log::info('prune.completed', [
                'model' => $event->model,
                'count' => $event->count,
            ]);
        });

        // Per-source ingest throttle: caps a runaway provider loop from
        // overwhelming the database, scoped to each source's ingest key.
        RateLimiter::for('ingest', function (Request $request) {
            return Limit::perMinute(60)->by((string) $request->route('ingestKey'));
        });
    }
}
