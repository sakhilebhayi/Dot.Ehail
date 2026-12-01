<?php

namespace App\Domain\Health;

use Illuminate\Support\Facades\Cache;

/**
 * Is the host cron (php artisan schedule:run every minute) actually running?
 *
 * The heartbeat is written only when a real `schedule:run` finishes (EhailPerfServiceProvider), never by the
 * request-driven fallback (RequestDrivenWork), so this answers "is the cron on", not "did a sweep run lately".
 */
final class SchedulerHeartbeat
{
    public static function ageSeconds(): ?int
    {
        $at = rescue(fn () => Cache::get(HealthReport::SCHEDULE_KEY), report: false);

        return is_numeric($at) ? max(0, now()->getTimestamp() - (int) $at) : null;
    }

    public static function alive(): bool
    {
        $age = self::ageSeconds();

        return $age !== null && $age <= (int) config('ehail_perf.request_driven.scheduler_stale_seconds', 180);
    }
}
