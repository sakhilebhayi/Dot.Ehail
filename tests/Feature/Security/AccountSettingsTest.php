<?php

namespace Tests\Feature\Security;

use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Http\Middleware\RequireRecentSignIn;
use App\Models\Ride;
use App\Models\User;
use App\Sso\EhailProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * EA-4 (docs/programme/EA_ENTERPRISE_AUDIT.md): InfoDot-signed-in people can see their sign-in, sign out other devices
 * and close their account without a local password (U-01, D-04); their name and email stay InfoDot's (U-04).
 */
class AccountSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dotsso.enabled' => true]);
    }

    private function ssoUser(array $attributes = []): User
    {
        return User::factory()->withPersonalTeam()->create(array_merge(['infodot_user_uuid' => (string) Str::uuid()], $attributes));
    }

    private function recent(): array
    {
        return [RequireRecentSignIn::SIGNED_IN_AT => time()];
    }

    public function test_the_account_page_points_sso_users_to_infodot_not_to_a_password_form(): void
    {
        $user = $this->ssoUser(['name' => 'Thandi Mokoena']);

        $this->actingAs($user)->get(route('account.settings'))
            ->assertOk()
            ->assertSee('Thandi Mokoena')
            ->assertSee('Change name, email or password at InfoDot')
            ->assertSee('Close my account')
            ->assertDontSee('Current password');
    }

    public function test_closing_needs_a_recent_sign_in_and_the_typed_confirmation(): void
    {
        $user = $this->ssoUser();

        $this->actingAs($user)->post(route('account.close'), ['confirm' => 'CLOSE'])->assertRedirect(route('password.confirm'));
        $this->assertDatabaseHas('users', ['id' => $user->id]);

        $this->actingAs($user)->withSession($this->recent())->from(route('account.settings'))
            ->post(route('account.close'), ['confirm' => 'close it'])->assertSessionHasErrors('confirm');
        $this->assertDatabaseHas('users', ['id' => $user->id]);

        $this->actingAs($user)->withSession($this->recent())->post(route('account.close'), ['confirm' => 'close'])
            ->assertSessionHasNoErrors()->assertRedirect('/')->assertSessionHas('status');
        // Deleted outright, or anonymised when the person has history (AccountClosure): either way the address is gone.
        $this->assertDatabaseMissing('users', ['email' => $user->email]);
    }

    public function test_signing_out_other_devices_keeps_this_one(): void
    {
        config(['session.driver' => 'database']);
        $user = $this->ssoUser();
        DB::table('sessions')->insert([
            ['id' => 'other-phone', 'user_id' => $user->id, 'ip_address' => '10.0.0.2', 'user_agent' => 'Mozilla/5.0 (Linux; Android 14) Chrome/131', 'payload' => '', 'last_activity' => time() - 600],
            ['id' => 'someone-else', 'user_id' => $this->ssoUser()->id, 'ip_address' => '10.0.0.3', 'user_agent' => 'x', 'payload' => '', 'last_activity' => time()],
        ]);

        $this->actingAs($user)->withSession($this->recent())->post(route('account.sign-out-others'))->assertRedirect(route('account.settings'));

        $this->assertDatabaseMissing('sessions', ['id' => 'other-phone']);
        $this->assertDatabaseHas('sessions', ['id' => 'someone-else']);
    }

    public function test_name_and_email_cannot_be_edited_locally_under_infodot_sign_in(): void
    {
        $user = $this->ssoUser(['name' => 'Thandi', 'email' => 'thandi@example.com']);

        $this->expectException(ValidationException::class);
        app(UpdateUserProfileInformation::class)->update($user, ['name' => 'Someone', 'email' => 'other@example.com']);
    }

    public function test_infodot_name_and_email_are_copied_at_sign_in(): void
    {
        $user = $this->ssoUser(['name' => 'Thandi', 'email' => 'thandi@example.com']);
        $this->ssoUser(['email' => 'taken@example.com']);

        app(EhailProvisioner::class)->afterSignIn($user, ['name' => 'Thandi Mokoena', 'email' => 'Thandi.M@example.com']);
        $this->assertSame('Thandi Mokoena', $user->fresh()->name);
        $this->assertSame('thandi.m@example.com', $user->fresh()->email);

        app(EhailProvisioner::class)->afterSignIn($user->fresh(), ['name' => 'Thandi Mokoena', 'email' => 'taken@example.com']);
        $this->assertSame('thandi.m@example.com', $user->fresh()->email, 'an address another account uses is not copied');
    }

    public function test_the_passenger_account_page_links_to_account_and_sign_in(): void
    {
        $this->actingAs($this->ssoUser())->get(route('ride.account'))
            ->assertOk()->assertSee(route('account.settings'), false)->assertDontSee('Profile and password');
    }

    public function test_a_closed_account_is_never_signed_in_again_or_re_identified(): void
    {
        // EA-8 (S-H1): history makes closure anonymise rather than delete.
        $user = $this->ssoUser(['name' => 'Thandi Mokoena', 'email' => 'thandi@example.com']);
        $uuid = $user->infodot_user_uuid;
        Ride::create(['passenger_id' => $user->id, 'pickup_address' => 'A', 'dropoff_address' => 'B', 'status' => 'completed', 'vehicle_type' => 'standard', 'estimated_fare' => 50]);

        $this->actingAs($user)->withSession($this->recent())->post(route('account.close'), ['confirm' => 'CLOSE'])->assertRedirect('/');

        $tombstone = User::findOrFail($user->id);
        $this->assertNotNull($tombstone->closed_at);
        $this->assertNull($tombstone->infodot_user_uuid, 'the InfoDot link is severed');

        $provisioner = app(EhailProvisioner::class);
        $this->assertNull($provisioner->findByUuid($uuid));
        $this->assertNull($provisioner->findByEmail('thandi@example.com'));

        $provisioner->afterSignIn($tombstone, ['name' => 'Thandi Mokoena', 'email' => 'thandi@example.com']);
        $this->assertSame('Closed account', $tombstone->fresh()->name, 'sign-in data is never copied onto a closed account');
    }
}
