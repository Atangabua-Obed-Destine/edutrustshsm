<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

// Two Laravel apps served by one Apache (XAMPP runs PHP in-process, threaded)
// share one process environment. Loading .env with putenv() let the other
// app's DB_DATABASE win, and an edutrust request queried paxhitestbed's
// database. Keep this app's settings out of the shared environment so every
// request reads its own .env.
\Illuminate\Support\Env::disablePutenv();

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => \App\Http\Middleware\CheckRole::class,
            'permission' => \App\Http\Middleware\CheckPermission::class,
            'school-level' => \App\Http\Middleware\RequiresSchoolLevel::class,
            'gce-centre' => \App\Http\Middleware\RequiresGceCentre::class,
        ]);
        $middleware->encryptCookies(except: [\App\Http\Middleware\SetLocale::COOKIE, \App\Http\Middleware\TellsFileIsReady::COOKIE]);
        $middleware->web(prepend: [
            \App\Http\Middleware\ResolveBranchContext::class,
        ]);
        $middleware->web(append: [
            \App\Http\Middleware\SetLocale::class,
            \App\Http\Middleware\SecurityHeaders::class,
            // The loading screen goes away when the file asked for has come.
            \App\Http\Middleware\TellsFileIsReady::class,
            // A password given by somebody else opens one page: choosing one's own.
            \App\Http\Middleware\OwnPassword::class,
            // Without a licence everything can be read and nothing changed.
            \App\Http\Middleware\LicenceKeeps::class,
            // Money moved in the books only after the review dialog (config/review.php).
            \App\Http\Middleware\RequireReview::class,
        ]);
        $middleware->redirectGuestsTo(function ($request) {
            // If the request is for the applicant portal, redirect to applicant login
            if ($request->is('apply', 'apply/*')) {
                return route('apply.login');
            }
            // If the request is for the parent/guardian portal, redirect to parent login
            if ($request->is('parent', 'parent/*')) {
                return route('parent.login');
            }
            return route('login');
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReportDuplicates();
        // An address or a record that is not there is met before the language
        // is set: its page spoke English to a school working in French.
        $exceptions->render(function (\Throwable $e, \Illuminate\Http\Request $request) {
            \App\Http\Middleware\SetLocale::speak($request);

            return null;
        });
        // MySQL is off: a page that asks it for nothing (round 4, P11).
        $exceptions->render(fn (\Throwable $e, \Illuminate\Http\Request $request) => \App\Support\DatabaseDown::is($e)
            ? \App\Support\DatabaseDown::respond($request) : null);
        // Signed out under a form: what was typed is kept (round 4, P14).
        $exceptions->render(fn (\Symfony\Component\HttpKernel\Exception\HttpException $e, \Illuminate\Http\Request $request) => $e->getPrevious() instanceof \Illuminate\Session\TokenMismatchException
            ? \App\Support\LostSession::respond($request) : null);
        // A posting into a closed month or year is a refusal, said in words
        // on the screen it came from (paxhitestbed round 4, U10).
        $exceptions->render(function (\App\Exceptions\ClosedPeriodException $e, \Illuminate\Http\Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withInput()->with('error', $e->getMessage());
        });
        $exceptions->render(fn (\App\Exceptions\LicenceRefusal $e, \Illuminate\Http\Request $request) => $request->expectsJson()
            ? response()->json(['message' => $e->getMessage()], 422) : back()->withInput()->with('error', $e->getMessage()));
        $exceptions->dontReport([\App\Exceptions\ClosedPeriodException::class, \App\Exceptions\LicenceRefusal::class]);
        // A value the database cannot keep: the form comes back as it was
        // typed, naming the box. It is still written to the log.
        $exceptions->render(fn (\PDOException $e, \Illuminate\Http\Request $request) => \App\Support\Refusal::respond($e, $request));
    })->create();
