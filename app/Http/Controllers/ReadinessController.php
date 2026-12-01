<?php

namespace App\Http\Controllers;

use App\Domain\Health\HealthReport;
use App\Domain\Health\RequestDrivenWork;
use App\Domain\Health\SchedulerHeartbeat;
use Illuminate\Http\JsonResponse;

/**
 * /up/ready: the check for an outside uptime monitor (EA-2, finding O-01).
 *
 * Laravel's /up only proves the app boots, and the in-app alert (ehail:health --alert) runs on the very cron it
 * would need to report on. This answers 503 when the database fails, the host cron (schedule:run) has stopped,
 * no queue worker has run lately, or the full health report is failing; 200 otherwise. Unauthenticated, so it
 * returns check names and states only; the detail stays in `php artisan ehail:health`.
 */
class ReadinessController extends Controller
{
    public function __invoke(HealthReport $report, RequestDrivenWork $work): JsonResponse
    {
        $full = $report->run();

        $checks = array_map(fn (array $c) => $c['status'], $full['checks']);
        $checks['cron'] = SchedulerHeartbeat::alive() ? HealthReport::OK : HealthReport::FAILING;
        $checks['queue_worker'] = $work->queueWorkerAlive() ? HealthReport::OK : HealthReport::FAILING;

        $status = HealthReport::worst(array_values($checks));
        $ready = $status !== HealthReport::FAILING;

        return response()->json([
            'status' => $ready ? ($status === HealthReport::OK ? 'ok' : 'degraded') : 'failing',
            'checks' => $checks,
        ], $ready ? 200 : 503)->header('Cache-Control', 'no-store');
    }
}
