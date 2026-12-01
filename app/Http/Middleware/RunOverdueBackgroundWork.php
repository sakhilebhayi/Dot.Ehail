<?php

namespace App\Http\Middleware;

use App\Domain\Health\RequestDrivenWork;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * After the response has gone to the browser, lets RequestDrivenWork do one unit of overdue safety or money work
 * while the host cron is stale (EA-2). Does nothing at all while the cron and queue worker are healthy.
 */
class RunOverdueBackgroundWork
{
    public function __construct(private readonly RequestDrivenWork $work) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if (! $this->work->enabled()) {
            return;
        }

        $this->work->runOnce();
    }
}
