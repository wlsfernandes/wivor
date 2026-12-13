<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/index';

    private const PHOTO_UPLOAD_FAILURE_REPORTS_PER_MINUTE = 600;

    /**
     * The controller namespace for the application.
     *
     * When present, controller route declarations will automatically be prefixed with this namespace.
     *
     * @var string|null
     */
    // protected $namespace = 'App\\Http\\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::prefix('api')
                ->middleware('api')
                ->namespace($this->namespace)
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/web.php'));

            Route::middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/admin.php'));

            Route::middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/frontend.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by(optional($request->user())->id ?: $request->ip());
        });

        RateLimiter::for('photographer-registration', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        RateLimiter::for('contact-form', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        // One report per failed file: a whole 500-photo batch can fail within a minute without losing reports.
        RateLimiter::for('photo-upload-failures', function (Request $request) {
            return Limit::perMinute(self::PHOTO_UPLOAD_FAILURE_REPORTS_PER_MINUTE)->by('photo-upload-failures|'.$request->user()->id);
        });

        // Per link, not per IP: one-click unsubscribes for many recipients arrive from the same mail provider servers.
        // The signature is part of the key because this runs before `signed`, so forged requests never use up a real link's budget.
        RateLimiter::for('crm-unsubscribe', function (Request $request) {
            return Limit::perMinute(10)->by('crm-unsubscribe|'.$request->path().'|'.$request->query('signature'));
        });
    }
}
