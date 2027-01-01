<?php

namespace App\Providers;

use App\Models\Expense;
use App\Models\Income;
use App\Models\PaymentAllocation;
use App\Models\StudentCredit;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Observers\ExpenseObserver;
use App\Observers\IncomeObserver;
use App\Observers\PaymentAllocationObserver;
use App\Observers\StudentCreditObserver;
use App\Observers\StudentEnrollmentObserver;
use App\Observers\StudentObserver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Asked by the menu and by a banner on several screens in the same
        // request; one instance means one count.
        $this->app->scoped(\App\Services\OutOfScopeService::class);
        $this->app->scoped(\App\Services\TeachingScope::class);
        $this->app->scoped(\App\Services\MarkDuties::class);
        // What happened in this request that a family is to hear about.
        $this->app->scoped(\App\Services\WhatsApp\News::class);
        $this->app->scoped(\App\Services\Licence::class);

        // Lets a school level's word list sit on top of lang/{locale}.json.
        // (extend, not singleton: the translation provider is deferred and
        // would replace a plain binding when it loads.)
        $this->app->extend('translation.loader', fn ($loader, $app) => new \App\Support\LevelFileLoader(
            $app['files'], [base_path('vendor/laravel/framework/src/Illuminate/Translation/lang'), $app['path.lang']]
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // One word for one thing in English; a string with no French says so
        // to the coverage test, not to the screen.
        \Illuminate\Support\Facades\Lang::handleMissingKeysUsing(fn (string $key, array $replace, ?string $locale) => $locale === 'en' ? \App\Support\HouseWords::say($key) : $key);

        $this->trustTheTunnel();

        // PDFs embed only the letters they use. DejaVu (which draws French
        // accents and FCFA) is embedded whole otherwise: paxhitestbed measured
        // a payslip at 880 KB, 27 KB with subsetting.
        config(['dompdf.options.enable_font_subsetting' => true]);

        $this->registerAuthorization();
        $this->registerRateLimiters();

        // Every scheduler run, and every reporting command started by a task of
        // its own, leaves a timestamp, so the EdutrustPay screen can say whether
        // reports go out on their own or nothing was ever set up on this
        // computer. See App\Services\EdutrustPay\SchedulerPulse.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Console\Events\CommandStarting::class, function ($event) {
            \App\Services\EdutrustPay\SchedulerPulse::commandStarting($event->command, ! $this->app->runningInConsole() || $this->app->runningUnitTests());
        });

        $this->recordSignIns();

        Student::observe(StudentObserver::class);
        StudentEnrollment::observe(StudentEnrollmentObserver::class);

        // OHADA auto-posting: turn operational facts into journal entries.
        Income::observe(IncomeObserver::class);
        Expense::observe(ExpenseObserver::class);

        // Fee revenue posts per ALLOCATION, not per payment: a payment can span
        // several fee categories, and the ledger needs to tell them apart.
        PaymentAllocation::observe(PaymentAllocationObserver::class);

        // An over-payment is a liability until it is applied to a fee.
        StudentCredit::observe(StudentCreditObserver::class);

        // Fees on accrual (off until php artisan fees:accrual --enable): a
        // fee's billing to 411 follows the fee record.
        \App\Models\StudentFee::observe(\App\Observers\StudentFeeObserver::class);

        $this->tellFamiliesOnWhatsApp();
    }

    /**
     * What a family hears about on WhatsApp once the page has gone back to the
     * browser (App\Services\WhatsApp\News; report cards are noted where they
     * are published), and a corrected phone box, which takes their answer along.
     */
    private function tellFamiliesOnWhatsApp(): void
    {
        $news = fn (): \App\Services\WhatsApp\News => app(\App\Services\WhatsApp\News::class);
        \App\Models\Payment::created(fn ($payment) => $news()->payment($payment));
        \App\Models\ParentPaymentSubmission::updated(fn ($sent) => $sent->wasChanged('status') && $sent->status === 'rejected' ? $news()->refused($sent) : null);
        \App\Models\AdmissionApplication::updated(fn ($application) => $application->wasChanged('status') ? $news()->application($application) : null);

        foreach (\App\Models\WhatsAppConsent::PEOPLE as $model) {
            $model::updated(fn ($person) => \App\Models\WhatsAppConsent::follow($person));
        }
    }

    /**
     * Who signed in, who tried and who left, on every portal, in the audit
     * log (round 4, P5). The password typed is never part of it.
     */
    private function recordSignIns(): void
    {
        $portal = fn (string $guard) => ['web' => 'staff', 'guardians' => 'parents', 'applicant' => 'admissions'][$guard] ?? $guard;
        $write = function (string $action, $event, array $more = []) use ($portal) {
            // Staff seeing the portal as a parent: the parent did not sign in, and
            // "impersonated" / "impersonation_ended" already say who did what.
            if ($event->guard === 'guardians' && \App\Support\StaffAsParent::active()) {
                return;
            }
            $account = $event->user;
            \App\Models\AuditLog::log($action, $account ? $account::class : null, $account?->getAuthIdentifier(), null, array_filter([
                'account' => $account ? \App\Support\Passwords::nameOf($account) : null,
                'portal' => $portal($event->guard),
            ] + $more));
        };

        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, fn ($e) => $write('signed_in', $e));
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Logout::class, fn ($e) => $e->user ? $write('signed_out', $e) : null);
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Failed::class, fn ($e) => $write('sign_in_failed', $e, [
            'email' => $e->credentials['email'] ?? $e->credentials['login_email'] ?? null,
        ]));
    }

    /**
     * Throttle credential submission on every portal.
     *
     * None of the three login endpoints (staff, parent, applicant) was rate
     * limited, so all three were open to unbounded credential stuffing.
     * Keyed on email + IP so one attacker cannot lock out a whole school behind
     * a shared NAT, nor hammer many accounts from one address.
     */
    private function registerRateLimiters(): void
    {
        RateLimiter::for('login', function (Request $request) {
            $identifier = (string) $request->input('email', $request->input('login_email', ''));

            return [
                Limit::perMinute(5)->by(mb_strtolower($identifier).'|'.$request->ip()),
                Limit::perMinute(20)->by($request->ip()),
            ];
        });
    }

    /**
     * Bridge the Role/Permission tables into Laravel's Gate.
     *
     * Every seeded permission becomes a gate ability under its own name
     * ("fee-collection.view"), so views can use @can / @canany and controllers
     * the `permission:` middleware without hand-defining ~150 gates.
     *
     * Returning null falls through to Gate's default deny, so an ability that
     * nobody granted is denied rather than silently allowed.
     */
    private function registerAuthorization(): void
    {
        Gate::before(function ($user, string $ability) {
            // Only staff users carry permissions. Guardians and applicants sit on
            // their own guards and must never be granted an admin ability.
            if (! $user instanceof User) {
                return null;
            }

            if ($user->role === 'super_admin') {
                return true;
            }

            return $user->hasPermission($ability) ? true : null;
        });
    }

    /**
     * Believe the tunnel in front of the school's server about the scheme
     * (https), port and visitor's address, so links come out https. The host
     * header is not trusted: a forged one could put another domain into
     * password-reset links. See config('app.trusted_proxies').
     */
    private function trustTheTunnel(): void
    {
        $proxies = array_values(array_filter(array_map('trim', explode(',', (string) config('app.trusted_proxies')))));
        if ($proxies === []) {
            return;
        }

        TrustProxies::at($proxies);
        TrustProxies::withHeaders(
            Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO
        );
    }
}
