<?php

namespace Tests\Feature\Comms;

use App\Domain\Comms\DeliveryWorker;
use App\Domain\Comms\Models\NotificationDelivery;
use App\Domain\Fleet\DriverApplications;
use App\Domain\Ops\Drivers\SuspensionService;
use App\Domain\Safety\Mail\SosAlertMail;
use App\Http\Middleware\RequireRecentSignIn;
use App\Models\User;
use App\Notifications\SecurityNoticeNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\ApprovesDriverDocuments;
use Tests\Concerns\CreatesEhailFixtures;
use Tests\Concerns\FleetFixtures;
use Tests\TestCase;

/**
 * EA-3 (docs/programme/EA_ENTERPRISE_AUDIT.md): drivers are told about decisions on their account (E-02, E-03),
 * security notices cover export and closure (E-06), direct mails are queued (E-05), stale trip email is skipped
 * (E-07) and plain-text mail is not HTML-escaped (E-09).
 */
class AccountNoticesTest extends TestCase
{
    use ApprovesDriverDocuments, CreatesEhailFixtures, FleetFixtures, RefreshDatabase {
        ApprovesDriverDocuments::approvedDocument insteadof FleetFixtures;
        ApprovesDriverDocuments::approveAllDocuments insteadof FleetFixtures;
    }

    private function inAppTypes(User $user): array
    {
        return DB::table('notification_deliveries')->where('user_id', $user->id)->where('channel', NotificationDelivery::IN_APP)->pluck('type')->all();
    }

    public function test_a_driver_is_told_when_their_application_is_decided(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $fleet = $this->fleetOwnedBy($owner);
        [$approved, $p1] = $this->fleetDriver($fleet, 'Thabo Mokoena', 'pending');
        [$rejected, $p2] = $this->fleetDriver($fleet, 'Lerato Dube', 'pending');

        app(DriverApplications::class)->approve($fleet, $p1->id, $owner);
        app(DriverApplications::class)->reject($fleet, $p2->id, $owner, 'Licence photo unreadable');

        $this->assertSame(['driver_application_decided'], $this->inAppTypes($approved));
        $this->assertSame(['driver_application_decided'], $this->inAppTypes($rejected));
        $this->assertStringContainsString('Licence photo unreadable', (string) DB::table('notifications')->where('notifiable_id', $rejected->id)->value('data'));
    }

    public function test_a_driver_is_told_about_suspension_lifting_and_appeal_decisions(): void
    {
        $driver = $this->makeApprovedDriver(online: false);
        $suspender = $this->makeOperator();
        $reviewer = $this->makeOperator();
        $service = app(SuspensionService::class);

        $suspension = $service->suspend($suspender, $driver, 'passenger_reports', 'Repeated no-shows');
        $service->appeal($driver, $suspension->fresh(), 'My phone was broken.');
        $service->decideAppeal($reviewer, $suspension->fresh(), 'upheld', 'Phone repair receipt seen.');

        $this->assertEqualsCanonicalizing(['driver_suspension_suspended', 'driver_suspension_appeal_upheld'], $this->inAppTypes($driver),
            'an upheld appeal is told once, not also as a separate lift');
    }

    public function test_security_notices_are_queued_and_cover_the_data_export(): void
    {
        Notification::fake();
        $this->assertInstanceOf(ShouldQueue::class, new SecurityNoticeNotification('x', 't', 'm'));
        $user = User::factory()->withPersonalTeam()->create();

        $this->actingAs($user)->withSession([RequireRecentSignIn::SIGNED_IN_AT => time()])->get(route('account.data-export'))->assertOk();

        Notification::assertSentTo($user, SecurityNoticeNotification::class, fn ($n) => $n->kind === 'data_exported');
    }

    public function test_a_trip_email_that_waited_an_hour_is_skipped_not_sent_late(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $id = DB::table('notification_deliveries')->insertGetId([
            'event_key' => 'ride:1:assigned', 'user_id' => $user->id, 'channel' => NotificationDelivery::EMAIL, 'category' => 'trip',
            'type' => 'driver_assigned', 'status' => NotificationDelivery::QUEUED, 'attempts' => 0,
            'created_at' => now()->subHours(3), 'updated_at' => now()->subHours(3), 'next_attempt_at' => now()->subHours(3),
        ]);

        app(DeliveryWorker::class)->deliverIds([$id]);

        $row = NotificationDelivery::findOrFail($id);
        $this->assertSame(NotificationDelivery::SKIPPED, $row->status);
        $this->assertSame('expired', $row->reason);
    }

    public function test_plain_text_safety_mail_is_not_html_escaped(): void
    {
        $text = (new SosAlertMail("Pieter O'Brien", 'Thandi & co', 'INC-1', '1 Dec 2026, 10:00 SAST', null, null, null, [['label' => 'Police', 'number' => '10111']], 'https://ehail.test/opt-out'))->render();

        $this->assertStringContainsString("Pieter O'Brien", $text);
        $this->assertStringNotContainsString('&#039;', $text);
        $this->assertStringNotContainsString('&amp;', $text);
    }
}
