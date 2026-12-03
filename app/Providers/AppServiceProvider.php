<?php

namespace App\Providers;

use App\Models\User;
use App\Services\Rbac\AuthorizationService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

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
        $this->configurePasswordPolicy();
        $this->configureRateLimiters();
        $this->configureRbacGate();
    }

    /**
     * Make every database-defined permission usable as a Gate ability, so a
     * feature can write `Gate::authorize('users.read')` or
     * `$user->can('users.read', ['read'])` as well as using the `permission`
     * route middleware (spec 02 section 3.1 names both as integration points).
     *
     * The callback returns null for any ability the policy does not define,
     * which leaves ordinary Gates and model policies - the ones specs 05 to 12
     * will register - completely unaffected.
     */
    protected function configureRbacGate(): void
    {
        Gate::before(function (Authenticatable $user, string $ability, array $arguments = []) {
            return $this->app->make(AuthorizationService::class)
                ->resolveAbility($user, $ability, $arguments);
        });
    }

    /**
     * The one definition of "configured password policy" (spec 01 section 3.1).
     * Password::defaults() is what the Form Requests reference.
     */
    protected function configurePasswordPolicy(): void
    {
        Password::defaults(function () {
            $rule = Password::min(8)->letters()->mixedCase()->numbers()->symbols();

            // uncompromised() calls the Have I Been Pwned API, which would make
            // tests depend on the network.
            return $this->app->isProduction() ? $rule->uncompromised() : $rule;
        });
    }

    /**
     * Named limiters used by routes/api.php. Limits come from
     * config/verification.php so the numbers stay in one place.
     */
    protected function configureRateLimiters(): void
    {
        RateLimiter::for('register', function (Request $request) {
            $limits = config('verification.rate_limits.register');

            return [
                Limit::perMinutes($limits['decay_minutes'], $limits['per_ip'])
                    ->by('register-ip:'.$request->ip()),
                // Keyed by a hash of the normalized address, never the address
                // itself (spec 03 section 2.1).
                Limit::perMinutes($limits['decay_minutes'], $limits['per_email'])
                    ->by('register-email:'.$this->emailKey($request)),
            ];
        });

        RateLimiter::for('register-verify', function (Request $request) {
            $limits = config('verification.rate_limits.verify');

            return [
                Limit::perMinutes($limits['decay_minutes'], $limits['per_ip'])
                    ->by('register-verify-ip:'.$request->ip()),
                // Guessing a 6-digit code is bounded by more than the 5
                // per-challenge attempts: a new attemptId does not reset this.
                Limit::perMinutes($limits['decay_minutes'], $limits['per_ip'])
                    ->by('register-verify-attempt:'.$this->attemptKey($request)),
            ];
        });

        RateLimiter::for('register-resend', function (Request $request) {
            $limits = config('verification.rate_limits.resend');

            return [
                Limit::perMinutes($limits['decay_minutes'], $limits['per_ip'])
                    ->by('register-resend-ip:'.$request->ip()),
                // The 60-second cooldown is enforced separately, on the
                // challenge itself; this caps the total per attempt.
                Limit::perMinutes($limits['decay_minutes'], $limits['per_ip'])
                    ->by('register-resend-attempt:'.$this->attemptKey($request)),
            ];
        });
    }

    /**
     * A stable, non-reversible key for the submitted email address.
     */
    protected function emailKey(Request $request): string
    {
        $email = $request->input('email');

        return hash('sha256', is_string($email) ? User::normalizeEmail($email) : '');
    }

    protected function attemptKey(Request $request): string
    {
        $attemptId = $request->input('attemptId');

        return is_string($attemptId) ? $attemptId : 'missing';
    }
}
