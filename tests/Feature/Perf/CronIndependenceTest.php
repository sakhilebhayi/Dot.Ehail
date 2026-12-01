<?php

namespace Tests\Feature\Perf;

use App\Domain\Dispatch\Exceptions\DispatchRefused;
use App\Domain\Health\HealthReport;
use App\Domain\Health\RequestDrivenWork;
use App\Domain\Rides\ScheduledRides;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * EA-2 (docs/programme/EA_ENTERPRISE_AUDIT.md section 6): what still happens while the host cron is off.
 */
class CronIndependenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ehail_perf.request_driven.enabled' => true]);
    }

    private function cronAlive(): void
    {
        Cache::forever(HealthReport::SCHEDULE_KEY, now()->getTimestamp());
        Cache::put(RequestDrivenWork::QUEUE_HEARTBEAT_KEY, now()->getTimestamp(), now()->addDay());
    }

    public function test_nothing_runs_while_the_cron_and_the_worker_are_healthy(): void
    {
        $this->cronAlive();

        $this->assertNull(app(RequestDrivenWork::class)->due());
        $this->assertNull(app(RequestDrivenWork::class)->runOnce());
    }

    public function test_with_the_cron_stale_one_overdue_task_runs_and_then_waits_for_its_interval(): void
    {
        config(['ehail_perf.request_driven.tasks' => ['ehail:safety-sweep' => 60]]);
        $work = app(RequestDrivenWork::class);

        $this->assertSame('ehail:safety-sweep', $work->runOnce());
        $this->assertNull($work->runOnce(), 'not again inside its 60 s interval');

        $this->travel(61)->seconds();
        $this->assertSame('ehail:safety-sweep', $work->runOnce());
    }

    public function test_the_most_overdue_task_goes_first(): void
    {
        config(['ehail_perf.request_driven.tasks' => ['ehail:safety-sweep' => 60, 'ehail:geo-purge' => 86400]]);
        $work = app(RequestDrivenWork::class);
        $work->runOnce();
        $work->runOnce();
        $this->travel(2)->hours();

        // safety-sweep is 120x overdue, geo-purge only just ran
        $this->assertSame('ehail:safety-sweep', $work->due());
    }

    public function test_queued_jobs_are_drained_when_no_worker_has_run(): void
    {
        config(['queue.default' => 'database']);
        Cache::forever(HealthReport::SCHEDULE_KEY, now()->getTimestamp()); // cron alive, worker not
        EaTwoProbeJob::dispatch();
        $this->assertSame(1, DB::table('jobs')->count());

        $this->assertSame('queue', app(RequestDrivenWork::class)->runOnce());

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertTrue(Cache::get('ea2-probe-ran'));
        $this->assertFalse(app(RequestDrivenWork::class)->queueWorkerAlive(), 'the fallback never counts as a live worker');
    }

    public function test_a_web_request_triggers_the_fallback_after_its_response(): void
    {
        config(['ehail_perf.request_driven.tasks' => ['ehail:safety-sweep' => 60]]);

        $this->get('/fares')->assertOk();

        $this->assertNull(app(RequestDrivenWork::class)->due(), 'the request ran the overdue sweep');
    }

    public function test_the_health_alert_also_runs_while_the_cron_is_stale(): void
    {
        config(['ehail_perf.request_driven.tasks' => ['ehail:health --alert' => 3600]]);

        $this->assertSame('ehail:health --alert', app(RequestDrivenWork::class)->runOnce());
    }

    public function test_it_can_be_switched_off(): void
    {
        config(['ehail_perf.request_driven.enabled' => false]);

        $this->assertNull(app(RequestDrivenWork::class)->due());
    }

    public function test_booking_ahead_is_refused_while_the_cron_is_stale(): void
    {
        config(['ehail_dispatch.scheduled.require_scheduler' => true]);

        try {
            ScheduledRides::assertBookable(now()->addHours(2));
            $this->fail('nothing would dispatch a scheduled ride without the cron');
        } catch (DispatchRefused $e) {
            $this->assertSame('scheduling_paused', $e->reason);
        }

        $this->cronAlive();
        ScheduledRides::assertBookable(now()->addHours(2));
        $this->addToAssertionCount(1);
    }

    public function test_readiness_fails_when_the_cron_or_worker_has_stopped(): void
    {
        $this->getJson('/up/ready')->assertStatus(503)
            ->assertJsonPath('status', 'failing')
            ->assertJsonPath('checks.cron', 'failing')
            ->assertJsonPath('checks.queue_worker', 'failing')
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->cronAlive();
        $body = $this->getJson('/up/ready')->json();
        $this->assertSame('ok', $body['checks']['cron']);
        $this->assertSame('ok', $body['checks']['queue_worker']);
        $this->assertIsString($body['checks']['database'], 'states only, no detail, on an unauthenticated route');
    }

    public function test_a_webhook_stranded_in_processing_is_handed_back(): void
    {
        $id = DB::table('payment_webhook_events')->insertGetId(['provider' => 'paystack', 'event_key' => str_repeat('b', 64), 'event' => 'charge.success', 'payload' => '{}', 'status' => 'processing', 'attempts' => 1, 'created_at' => now()->subHour(), 'updated_at' => now()->subMinutes(20)]);

        Artisan::call('money:sweep');

        $this->assertNotSame('processing', DB::table('payment_webhook_events')->where('id', $id)->value('status'));
    }
}

class EaTwoProbeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        Cache::forever('ea2-probe-ran', true);
    }
}
