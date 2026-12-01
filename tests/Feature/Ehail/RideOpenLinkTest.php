<?php

namespace Tests\Feature\Ehail;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesEhailFixtures;
use Tests\TestCase;

/**
 * EA-5 (U-02, U-05, U-07, U-08): notice links open each person's Route Line ride page; the contact page and
 * security.txt exist; the fare calculator's CSP uses the nonce, not 'unsafe-inline'.
 */
class RideOpenLinkTest extends TestCase
{
    use CreatesEhailFixtures, RefreshDatabase;

    public function test_the_ride_link_opens_the_right_page_for_each_person(): void
    {
        $driver = $this->makeApprovedDriver();
        $passenger = User::factory()->withPersonalTeam()->create();
        $ride = $this->makeRide(['driver_id' => $driver->id, 'status' => 'completed'], $passenger);
        $operator = $this->makeOperator();
        $stranger = User::factory()->withPersonalTeam()->create();

        $this->actingAs($passenger)->get(route('rides.open', $ride))->assertRedirect(route('ride.trip', $ride));
        $this->actingAs($driver)->get(route('rides.open', $ride))->assertRedirect(route('drive.trips.show', $ride));
        $this->actingAs($operator)->get(route('rides.open', $ride))->assertRedirect(route('ops.rides.show', $ride));
        $this->actingAs($stranger)->get(route('rides.open', $ride))->assertForbidden();
    }

    public function test_contact_page_and_security_txt_are_public(): void
    {
        $this->get('/contact')->assertOk()->assertSee('10111')->assertSee('support@infodot.co.za');
        $this->get('/.well-known/security.txt')->assertOk()->assertSee('Contact: mailto:privacy@infodot.co.za')->assertSee('Expires:');
    }

    public function test_the_fare_calculator_policy_has_no_inline_script_allowance(): void
    {
        config(['security.csp_report_only' => false]);
        $policy = (string) $this->get(route('fares.calculator'))->assertOk()->headers->get('Content-Security-Policy');

        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-[^']+'/", $policy);
        $this->assertDoesNotMatchRegularExpression("/script-src[^;]*'unsafe-inline'/", $policy);
    }
}
