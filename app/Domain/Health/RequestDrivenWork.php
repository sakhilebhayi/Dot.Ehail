<?php

namespace App\Domain\Health;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Background work that must not wait for the host cron (EA-2; findings X-02, M-02, F-01, E-01, D-02).
 *
 * On shared cPanel hosting both the scheduler and the queue worker are cron lines. When they stop (today the
 * owner has paused Ehail's cron), SOS incidents stop escalating, completed rides are never settled and queued
 * notifications never leave. This runs AFTER a web response has been sent, only while the real cron is stale:
 *
 *  - drain a few queued jobs (settlement, cancellation fees, Paystack webhooks, notifications) when no queue
 *    worker has run lately, at most every queue_drain_every_seconds, capped in jobs and seconds;
 *  - otherwise run the single most overdue task from config('ehail_perf.request_driven.tasks'), each no more
 *    often than its interval.
 *
 * One runner at a time (cache lock), one unit of work per request, nothing at all while the cron is healthy.
 * Reports, statements, payouts, incentives and analytics stay with the real cron on purpose.
 */
class RequestDrivenWork
{
    public const QUEUE_HEARTBEAT_KEY = 'ehail:health:queue-worker';

    private const LAST_RUN_PREFIX = 'ehail:request-driven:last:';

    private static bool $running = false;

    public static function isRunning(): bool
    {
        return self::$running;
    }

    public function enabled(): bool
    {
        return (bool) config('ehail_perf.request_driven.enabled', true);
    }

    /**
     * What this request would do now, without doing it: "queue", a command name, or null.
     */
    public function due(): ?string
    {
        if (! $this->enabled() || SchedulerHeartbeat::alive() && $this->queueWorkerAlive()) {
            return null;
        }

        $cfg = config('ehail_perf.request_driven');

        if (! $this->queueWorkerAlive() && $this->queueHasWork() && $this->elapsed('queue', (int) $cfg['queue_drain_every_seconds'])) {
            return 'queue';
        }

        if (SchedulerHeartbeat::alive()) {
            return null;
        }

        $mostOverdue = null;
        $worst = 0.0;

        foreach ((array) $cfg['tasks'] as $command => $every) {
            $since = $this->secondsSince($command);
            $ratio = $since === null ? PHP_INT_MAX : $since / max(1, (int) $every);

            if ($ratio >= 1 && $ratio > $worst) {
                [$mostOverdue, $worst] = [$command, $ratio];
            }
        }

        return $mostOverdue;
    }

    /**
     * Do at most one unit of work. Returns what ran, or null.
     */
    public function runOnce(): ?string
    {
        $work = $this->due();

        if ($work === null) {
            return null;
        }

        $lock = Cache::lock('ehail:request-driven:runner', 120);

        if (! $lock->get()) {
            return null;
        }

        self::$running = true;

        try {
            // Re-check under the lock: another request may have just done it.
            if ($this->due() !== $work) {
                return null;
            }

            $this->markRan($work);
            $cfg = config('ehail_perf.request_driven');
            // A web worker must not be held indefinitely (EA-8, M-1): the lock (120 s) outlives this cap.
            @set_time_limit(max(10, (int) ($cfg['task_max_seconds'] ?? 50)));

            if ($work === 'queue') {
                Artisan::call('queue:work', [
                    '--stop-when-empty' => true,
                    '--max-jobs' => (int) $cfg['queue_drain_max_jobs'],
                    '--max-time' => (int) $cfg['queue_drain_max_seconds'],
                    '--tries' => 3,
                    '--timeout' => 60,
                ]);
            } else {
                Artisan::call($work);
            }

            Log::info('Request-driven background work ran while the host cron is stale.', ['work' => $work]);

            return $work;
        } catch (Throwable $e) {
            Log::warning('Request-driven background work failed.', ['work' => $work, 'error' => class_basename($e)]);

            return null;
        } finally {
            self::$running = false;
            $lock->release();
        }
    }

    public function queueWorkerAlive(): bool
    {
        $at = rescue(fn () => Cache::get(self::QUEUE_HEARTBEAT_KEY), report: false);

        return is_numeric($at) && now()->getTimestamp() - (int) $at <= (int) config('ehail_perf.request_driven.queue_worker_stale_seconds', 300);
    }

    private function queueHasWork(): bool
    {
        if (config('queue.default') !== 'database') {
            return false;
        }

        return rescue(fn () => DB::table((string) config('queue.connections.database.table', 'jobs'))
            ->whereNull('reserved_at')->where('available_at', '<=', now()->getTimestamp())->exists(), false, report: false);
    }

    private function elapsed(string $work, int $every): bool
    {
        $since = $this->secondsSince($work);

        return $since === null || $since >= $every;
    }

    private function secondsSince(string $work): ?int
    {
        $at = rescue(fn () => Cache::get(self::LAST_RUN_PREFIX.$work), report: false);

        return is_numeric($at) ? now()->getTimestamp() - (int) $at : null;
    }

    private function markRan(string $work): void
    {
        Cache::put(self::LAST_RUN_PREFIX.$work, now()->getTimestamp(), now()->addDays(2));
    }
}
