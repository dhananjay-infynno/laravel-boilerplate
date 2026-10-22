<?php

namespace App\Providers;

use App\Enums\Permission as PermissionEnum;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Support\Str;
use Dedoc\Scramble\Scramble;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Laravel\Passport\Passport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Date;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Notification;
use Illuminate\Notifications\ChannelManager;
use App\Channels\DatabaseChannel;
use App\Channels\FcmChannel;
use Illuminate\Support\ServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Validation\Rules\Password;
use Illuminate\Support\Facades\RateLimiter;
use Dedoc\Scramble\Support\Generator\OpenApi;
use App\Support\Scramble\GetQBParameterExtractor;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Dedoc\Scramble\Configuration\ParametersExtractors;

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
        // Strict mode for preventing N+1 queries for development environment
        Model::shouldBeStrict(! $this->app->isProduction());

        $this->configureDefaults();
        $this->configureRateLimiting();
        $this->configureSuperAdmin();

        /*
         * The `fcm` notification channel.
         *
         * Registered by name so a notification can put `'fcm'` in its `via()`
         * alongside `'database'` and `'mail'`. Resolved from the container, so
         * FcmClient gets its config and can be swapped in a test.
         */
        Notification::resolved(function (ChannelManager $service): void {
            $service->extend('fcm', fn ($app) => $app->make(FcmChannel::class));

            /*
             * `database` is REPLACED, not added.
             *
             * This project's `notifications` table is not the one
             * `notifications:table` generates — it carries `user_id` (NOT NULL),
             * `sent_by`, `title` and `description`, and the whole app reads the
             * list by `user_id`. Laravel's channel knows about none of them, so
             * every database notification failed on insert with "Field 'user_id'
             * doesn't have a default value".
             *
             * Overriding the driver fixes all six senders at once and keeps the
             * repository's own convention — `via()` still just says 'database'.
             */
            $service->extend('database', fn ($app) => $app->make(DatabaseChannel::class));
        });

        // Configure Passport
        Passport::tokensExpireIn(now()->addDays(15));
        Passport::refreshTokensExpireIn(now()->addDays(30));
        Passport::personalAccessTokensExpireIn(now()->addMonths(6));

        if ($this->app->runningInConsole()) {
            $this->commands([]);
        }

        Scramble::configure()
            ->routes(function (Route $route) {
                return Str::startsWith($route->uri, 'api/')
                    && ! Str::startsWith($route->uri, 'api/admin')
                    && ! Str::startsWith($route->uri, 'api/organizer')
                    && ! Str::startsWith($route->uri, 'api/usher');
            })
            ->withDocumentTransformers(function (OpenApi $openApi) {
                $openApi->secure(SecurityScheme::http('bearer'));
            })
            ->withParametersExtractors(function (ParametersExtractors $extractors) {
                $extractors->append([GetQBParameterExtractor::class]);
            })
            ->expose(
                ui: '/developer/docs/api',
                document: '/developer/docs/api.json',
            );

        Scramble::registerApi('admin', ['api_path' => 'api/admin'])
            ->routes(fn (Route $route) => Str::startsWith($route->uri, 'api/admin'))
            ->expose(
                ui: '/docs/admin/api',
                document: '/docs/admin/api.json',
            );

        Scramble::registerApi('organizer', ['api_path' => 'api/organizer'])
            ->routes(fn (Route $route) => Str::startsWith($route->uri, 'api/organizer'))
            ->expose(
                ui: '/docs/organizer/api',
                document: '/docs/organizer/api.json',
            );

        Scramble::registerApi('usher', ['api_path' => 'api/usher'])
            ->routes(fn (Route $route) => Str::startsWith($route->uri, 'api/usher'))
            ->expose(
                ui: '/docs/usher/api',
                document: '/docs/usher/api.json',
            );
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        // Use CarbonImmutable for dates to prevent accidental mutation and ensure safe date handling
        Date::use(CarbonImmutable::class);

        // Prevent destructive commands in production environment
        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(
            fn (): ?Password => app()->isProduction()
                ? Password::min(10)
                    ->mixedCase()       // At least 1 upper and 1 lower case
                    ->numbers()         // At least 1 number
                    ->symbols()         // At least 1 special character
                : null
        );
    }

    /**
     * `super-admin` holds every permission, always.
     *
     * ── Why this is code and not rows ───────────────────────────────────────
     *
     * The seeder re-syncs `super-admin` to the full enum on every run, which is
     * correct and is not enough: between adding a case to `App\Enums\Permission`
     * and somebody remembering to run the seeder, the new permission is held by
     * NOBODY. And a permission nobody holds cannot be granted — `RoleService`
     * refuses to hand out what the actor does not have, by design — so the
     * system is stuck until someone edits the database by hand. That is exactly
     * what happened with `ledger.view`.
     *
     * A `Gate::before` removes the window entirely. Add a case, save the file,
     * and the super-admin has it.
     *
     * ── Scoped to this enum, deliberately ───────────────────────────────────
     *
     * The tempting version is `return $user->hasRole(...) ? true : null` with no
     * condition, and it is wrong. `Gate::before` fires for EVERY ability, which
     * includes the model policies guarding customer data — so the blanket form
     * would quietly let a super-admin pass an `EntryPolicy` check on somebody
     * else's entry. "Can administer the application" and "may read this
     * customer's cashbook" are different questions, and `ledger.view` exists
     * precisely because the second one is answered separately and audited.
     *
     * `tryFrom` returning null for anything that is not a staff permission also
     * keeps this off the hot path: policy checks short-circuit on an in-memory
     * enum lookup and never reach `hasRole`.
     */
    protected function configureSuperAdmin(): void
    {
        Gate::before(function (Authorizable $user, string $ability): ?bool {
            if (PermissionEnum::tryFrom($ability) === null) {
                // Not one of ours — a policy ability. Let it decide.
                return null;
            }

            /*
             * `null`, never `false`, when the role is absent.
             *
             * `false` from a `before` callback is a veto that stops Spatie's own
             * check from ever running, which would deny every permission to
             * everybody who is not a super-admin — the whole panel, dark.
             */
            return method_exists($user, 'hasRole')
                && $user->hasRole(PermissionEnum::SUPER_ADMIN_ROLE)
                    ? true
                    : null;
        });
    }

    /**
     * Configure the rate limiters for the application.
     */
    protected function configureRateLimiting(): void
    {
        /*
         * Push-token registration: 6 writes a minute per account.
         *
         * A healthy client sends its token once per launch and once per
         * rotation — single digits a DAY. The general `api` limit (60/min)
         * allowed a looping client to send one every second, each costing a
         * Passport token check and a DB write, and a phone stuck in that loop
         * exhausted the PHP workers and took the API down. Six a minute is
         * generous for every real case and turns the next loop into cheap 429s.
         *
         * Keyed on the user, not the IP: behind ngrok (and most proxies) every
         * client arrives from the same address, so an IP key would let one
         * broken phone lock everybody else out of registering.
         */
        RateLimiter::for('push-tokens', function (Request $request) {
            return Limit::perMinute(6)->by('push-tokens:'.($request->user()?->id ?: $request->ip()));
        });

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)
                ->by($request->user()?->id ?: $request->ip())
                ->response(function (Request $request, array $headers) {
                    return response()->json([
                        'message' => 'You have exceeded the maximum number of allowed requests. Please try again later.',
                    ], 429, $headers);
                });
        });
    }
}
