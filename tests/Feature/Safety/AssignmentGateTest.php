<?php

namespace Tests\Feature\Safety;

use App\Domain\Dispatch\Dispatcher;
use App\Domain\Dispatch\Exceptions\DispatchRefused;
use App\Domain\Dispatch\Models\DriverAvailability;
use App\Domain\Dispatch\Models\RideOffer;
use App\Domain\Ops\Access\OpsRoleAssignment;
use App\Domain\Payments\Exceptions\PaymentMethodRefused;
use App\Domain\Payments\Models\RidePaymentChoice;
use App\Domain\Payments\PaymentMethods;
use App\Domain\Verification\Models\VerificationDocument;
use App\Enums\RideStatus;
use App\Models\AuditLog;
use App\Models\DriverProfile;
use App\Models\Ride;
use App\Models\User;
use App\Services\Ehail\InvalidRideTransition;
use App\Services\Ehail\RideLifecycle;
use App\Support\CsvCell;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesDispatchFixtures;
use Tests\Concerns\CreatesEhailFixtures;
use Tests\TestCase;

/**
 * EA-1 (docs/programme/EA_ENTERPRISE_AUDIT.md): the go-online gate is applied again whenever a driver takes a
 * ride (X-01, F-02, F-05), payment choice is frozen on every terminal status (M-01), operator-entered fares are
 * bounded (M-03), repeat PIN lockouts grow (X-03) and CSV cells are neutralised (S-04).
 */
class AssignmentGateTest extends TestCase
{
    use CreatesDispatchFixtures, CreatesEhailFixtures, RefreshDatabase {
        CreatesDispatchFixtures::passenger insteadof CreatesEhailFixtures;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeQuotes();
    }

    private function expireLicence(User $driver): void
    {
        $profile = DriverProfile::withoutGlobalScope('user')->where('user_id', $driver->id)->firstOrFail();
        // Still "approved": the daily expiry sweep (cron) has not run, which is exactly the gap.
        VerificationDocument::where('driver_profile_id', $profile->id)->whereNull('vehicle_id')->firstOrFail()
            ->forceFill(['expires_on' => today()->subDay()->toDateString()])->save();
    }

    private function assertTakenOffline(User $driver): void
    {
        $this->assertFalse((bool) DriverProfile::withoutGlobalScope('user')->where('user_id', $driver->id)->value('is_online'));
        $this->assertSame(DriverAvailability::OFFLINE, DriverAvailability::where('user_id', $driver->id)->value('state'));
        $this->assertTrue(AuditLog::where('action', 'driver.forced_offline')->exists());
    }

    public function test_an_online_driver_whose_document_lapsed_is_not_offered_rides_and_is_taken_offline(): void
    {
        $lapsed = $this->onlineDriverAt(...$this->northOfPickup(200));
        $valid = $this->onlineDriverAt(...$this->northOfPickup(900));
        $this->expireLicence($lapsed);

        $ride = $this->requestRide();

        $offer = RideOffer::where('pending_ride_id', $ride->id)->first();
        $this->assertNotNull($offer);
        $this->assertSame($valid->id, $offer->driver_id, 'the nearer driver with a lapsed document is skipped');
        $this->assertTakenOffline($lapsed);
    }

    public function test_an_offer_made_before_the_document_lapsed_cannot_be_accepted(): void
    {
        $driver = $this->onlineDriverAt(...$this->northOfPickup(200));
        $ride = $this->requestRide();
        $offer = RideOffer::where('pending_ride_id', $ride->id)->firstOrFail();
        $this->expireLicence($driver);

        try {
            app(Dispatcher::class)->offerResponse($offer, $driver, 'accept');
            $this->fail('an ineligible driver must not be assigned');
        } catch (DispatchRefused $e) {
            $this->assertSame('not_eligible', $e->reason);
            $this->assertSame(403, $e->status);
        }

        $this->assertNull($ride->fresh()->driver_id);
        $this->assertTakenOffline($driver);
    }

    public function test_an_open_board_claim_re_checks_eligibility(): void
    {
        config(['ehail_dispatch.open_board_after_seconds' => 0]);
        $driver = $this->onlineDriverAt(...$this->northOfPickup(200));
        $ride = $this->requestRide();
        $this->expireLicence($driver);

        $this->expectException(InvalidRideTransition::class);

        try {
            app(Dispatcher::class)->claimFromBoard($ride->fresh(), $driver);
        } finally {
            $this->assertNull($ride->fresh()->driver_id);
            $this->assertTakenOffline($driver);
        }
    }

    public function test_a_verified_driver_still_claims_from_the_board(): void
    {
        config(['ehail_dispatch.open_board_after_seconds' => 0]);
        $driver = $this->onlineDriverAt(...$this->northOfPickup(200));
        $ride = $this->requestRide();

        app(Dispatcher::class)->claimFromBoard($ride->fresh(), $driver);

        $this->assertSame($driver->id, $ride->fresh()->driver_id);
    }

    public function test_off_the_board_only_a_live_offer_lets_a_driver_claim(): void
    {
        config(['ehail_dispatch.open_board_after_seconds' => 600]);
        $driver = $this->onlineDriverAt(...$this->northOfPickup(200));
        $ride = $this->requestRide();
        RideOffer::where('pending_ride_id', $ride->id)->update(['expires_at' => now()->subSecond()]);

        $this->expectException(InvalidRideTransition::class);
        app(Dispatcher::class)->claimFromBoard($ride->fresh(), $driver);
    }

    public function test_the_payment_choice_is_frozen_on_every_terminal_status(): void
    {
        foreach ([RideStatus::CancelledByPassenger, RideStatus::CancelledByDriver, RideStatus::CancelledByOperator, RideStatus::NoShow, RideStatus::Failed, RideStatus::Expired, RideStatus::Completed, RideStatus::NeedsReview] as $status) {
            $ride = $this->makeRide(['status' => $status->value]);

            try {
                app(PaymentMethods::class)->chooseForRide($ride, User::findOrFail($ride->passenger_id), RidePaymentChoice::CASH, null);
                $this->fail("switching to cash after {$status->value} must be refused");
            } catch (PaymentMethodRefused) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * @return array{0: Ride, 1: User}
     */
    private function rideInProgress(): array
    {
        config(['ehail_dispatch.pin.required' => false]);
        $driver = $this->onlineDriverAt(...$this->northOfPickup(200));
        $ride = $this->requestRide();
        $dispatcher = app(Dispatcher::class);
        $dispatcher->offerResponse(RideOffer::where('pending_ride_id', $ride->id)->firstOrFail(), $driver, 'accept');

        foreach ([RideStatus::DriverArriving, RideStatus::DriverArrived, RideStatus::InProgress] as $stage) {
            $dispatcher->advance($ride->fresh(), $driver, $stage);
        }

        return [$ride->fresh(), $driver];
    }

    public function test_an_operator_cannot_enter_a_fare_far_above_the_quote(): void
    {
        [$ride] = $this->rideInProgress(); // quoted R85.00: the bound is 85 + max(50 %, R200) = R285
        $agent = $this->makeOperator();
        OpsRoleAssignment::create(['user_id' => $agent->id, 'role' => 'ops_agent']);

        try {
            app(RideLifecycle::class)->operatorComplete($ride, $agent, 500.00, 'meter dispute');
            $this->fail('R500 on an R85 quote needs an admin');
        } catch (InvalidRideTransition $e) {
            $this->assertStringContainsString('285.00', $e->getMessage());
        }

        $this->assertSame('in_progress', $ride->fresh()->status);

        app(RideLifecycle::class)->operatorComplete($ride->fresh(), $agent, 250.00, 'long detour agreed');
        $this->assertSame(25000, $ride->fresh()->final_fare_minor);
    }

    public function test_an_ops_admin_may_enter_a_fare_above_the_bound(): void
    {
        [$ride] = $this->rideInProgress();
        $admin = $this->makeOperator();
        OpsRoleAssignment::create(['user_id' => $admin->id, 'role' => 'admin']);

        app(RideLifecycle::class)->operatorComplete($ride, $admin, 500.00, 'toll and airport surcharge, receipts seen');

        $this->assertSame(50000, $ride->fresh()->final_fare_minor);
    }

    public function test_repeat_pin_lockouts_on_one_ride_wait_longer_each_time(): void
    {
        $driver = $this->onlineDriverAt(...$this->northOfPickup(200));
        $ride = $this->requestRide();
        $dispatcher = app(Dispatcher::class);
        $dispatcher->offerResponse(RideOffer::where('pending_ride_id', $ride->id)->firstOrFail(), $driver, 'accept');
        $dispatcher->advance($ride->fresh(), $driver, RideStatus::DriverArriving);
        $dispatcher->advance($ride->fresh(), $driver, RideStatus::DriverArrived);
        $wrong = $ride->fresh()->pin_encrypted === '0000' ? '1111' : '0000';

        $lockFor = function () use ($dispatcher, $ride, $driver, $wrong): int {
            for ($i = 1; $i <= 5; $i++) {
                try {
                    $dispatcher->advance($ride->fresh(), $driver, RideStatus::InProgress, $wrong);
                } catch (DispatchRefused) {
                }
            }

            return (int) round(now()->diffInMinutes($ride->fresh()->pin_locked_until));
        };

        $this->assertSame(10, $lockFor());
        $this->travel(11)->minutes();
        $this->assertSame(20, $lockFor());
        $this->travel(21)->minutes();
        $this->assertSame(40, $lockFor());
    }

    public function test_csv_cells_that_a_spreadsheet_would_run_are_neutralised(): void
    {
        foreach (['=1+1', '+SUM(1)', '-cmd', '@SUM(A1)', "\tTAB", "\rCR"] as $formula) {
            $this->assertSame("'".$formula, CsvCell::safe($formula));
        }

        $this->assertSame('-12.50', CsvCell::safe('-12.50'), 'real numbers stay numeric');
        $this->assertSame('Thandi', CsvCell::safe('Thandi'));
        $this->assertSame(42, CsvCell::safe(42));
    }

    public function test_the_ecosystem_hand_off_refuses_a_same_site_post_without_origin(): void
    {
        Http::fake();

        // A sibling *.infodot.co.za page is "same-site": refused before the token is ever sent to InfoDot.
        $this->post('/auth/ecosystem', ['token' => 'x'], ['Sec-Fetch-Site' => 'same-site'])->assertStatus(303);
        $this->assertGuest();
        Http::assertNothingSent();
    }
}
