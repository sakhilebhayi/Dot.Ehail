<?php

use App\Domain\Integration\Http\JsonErrorPolicy;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\EnsurePlatformOperator;
use App\Http\Middleware\FollowBusinessContext;
use App\Http\Middleware\RunOverdueBackgroundWork;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'operator' => EnsurePlatformOperator::class,
        ]);

        // Baseline browser protections (enforced headers plus a report-only CSP) on every response.
        $middleware->append(SecurityHeaders::class);

        // EA-2: while the host cron is stale, one unit of overdue safety/money work runs after the response.
        $middleware->append(RunOverdueBackgroundWork::class);

        // R-81: the follow of a person's companies from InfoDot (FollowBusinessContext, off unless DOTCONNECT_ENABLED) is
        // in no middleware group and is not global: it is route middleware on the fleet and business back-office routes
        // only (routes/ehail/fleet.php, routes/ehail/business.php), so a ride, a driver's trip, a location ping, SOS,
        // dispatch, a payment and the webhook never build or run it. Those routes name it after the company check, and
        // it has to run before it, so the two are named here in that order, at the place the company check already
        // runs (after the route's bindings). The company check keeps its place on every route.
        $middleware->appendToPriorityList(SubstituteBindings::class, FollowBusinessContext::class);
        $middleware->appendToPriorityList(FollowBusinessContext::class, EnsureCompanyEntitled::class);

        // Paystack's webhook is server to server and signed; it carries no CSRF token. The browser
        // posts CSP violation reports to /csp-report on its own, also without a token.
        $middleware->preventRequestForgery(except: ['webhooks/paystack', 'csp-report']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // One JSON error policy for every Dot.Ehail API (docs/R46_INTEGRATION.md section 4, D-711).
        JsonErrorPolicy::register($exceptions);
    })->create();
