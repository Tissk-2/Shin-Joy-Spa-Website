<?php

namespace App\Providers;

use App\Contracts\PaymentGateway;
use App\Http\Responses\NeutralPasswordResetLinkResponse;
use App\Support\Payments\MidtransGateway;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(
            FailedPasswordResetLinkRequestResponse::class,
            NeutralPasswordResetLinkResponse::class,
        );
        $this->app->singleton(
            SuccessfulPasswordResetLinkRequestResponse::class,
            NeutralPasswordResetLinkResponse::class,
        );
        $this->app->singleton(PaymentGateway::class, MidtransGateway::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The E2E runner passes its own hot file so browser tests never read or
        // clobber the developer's public/hot. env() is used because this is a
        // test-runner process variable, not app configuration; the redirect is
        // testing-only because production can never be redirected.
        if ($this->app->environment('testing')) {
            $hotFile = env('LARAVEL_VITE_HOT_FILE');

            if (is_string($hotFile) && $hotFile !== '') {
                Vite::useHotFile($hotFile);
            }
        }

        URL::forceRootUrl((string) config('app.url'));
        // Without this the request's own scheme wins, so a reset requested over
        // plain HTTP would mail an http:// link.
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        // Escapes Markdown in mail echoes, so a customer name such as
        // "[Verify here](https://…)" stays text instead of becoming a link.
        Markdown::withSecuredEncoding();

        // Fails loudly in tests and local runs when a relation is loaded one
        // query per row (N+1). Other environments keep Laravel's default.
        Model::preventLazyLoading($this->app->environment('local', 'testing'));

        RateLimiter::for('booking-store', fn (Request $request): array => [
            Limit::perMinute(6)->by('user:'.$request->user()?->getAuthIdentifier()),
            Limit::perMinute(20)->by('ip:'.$request->ip()),
        ]);

        RateLimiter::for('booking-availability', function (Request $request): array {
            $userId = $request->user()?->getAuthIdentifier();
            $sessionCookie = $request->hasSession()
                ? $request->cookies->get($request->session()->getName())
                : null;
            if ($userId !== null) {
                $actorLimit = Limit::perMinute(60)->by('availability-user:'.$userId);
            } elseif (is_string($sessionCookie) && $sessionCookie !== '' && $sessionCookie === $request->session()->getId()) {
                $actorLimit = Limit::perMinute(30)->by('availability-session:'.$sessionCookie);
            } else {
                $actorLimit = Limit::perMinute(30)->by('availability-guest-ip:'.$request->ip());
            }

            return [
                $actorLimit,
                Limit::perMinute(120)->by('availability-ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('profile-destroy', fn (Request $request): array => [
            Limit::perMinute(5)->by('user:'.$request->user()?->getAuthIdentifier()),
            Limit::perMinute(20)->by('ip:'.$request->ip()),
        ]);

        RateLimiter::for('password-update', fn (Request $request): array => [
            Limit::perMinute(5)->by('user:'.$request->user()?->getAuthIdentifier()),
            Limit::perMinute(20)->by('ip:'.$request->ip()),
        ]);

        RateLimiter::for('admin-booking-status', fn (Request $request): array => [
            Limit::perMinute(30)->by('admin:'.$request->user()?->getAuthIdentifier().'|ip:'.$request->ip()),
            Limit::perHour(100)->by('ip:'.$request->ip()),
        ]);

        RateLimiter::for('catalog-write', fn (Request $request): array => [
            Limit::perMinute(20)->by('admin:'.$request->user()?->getAuthIdentifier().'|ip:'.$request->ip()),
            Limit::perHour(100)->by('ip:'.$request->ip()),
        ]);

        RateLimiter::for('room-write', fn (Request $request): array => [
            Limit::perMinute(20)->by('room-user:'.$request->user()?->getAuthIdentifier()),
            Limit::perHour(100)->by('room-ip:'.$request->ip()),
        ]);
    }
}
