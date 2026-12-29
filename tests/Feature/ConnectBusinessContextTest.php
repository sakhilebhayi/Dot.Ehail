<?php

namespace Tests\Feature;

use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Domain\Business\Models\BusinessDepartment;
use App\Domain\Business\Models\BusinessMember;
use App\Domain\Dispatch\AvailabilityService;
use App\Domain\Fleet\Models\FleetMember;
use App\Enums\RideStatus;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Listeners\ApplyConnectEvent;
use App\Models\DriverProfile;
use App\Models\Fleet;
use App\Models\Ride;
use App\Models\Team;
use App\Models\User;
use App\Sso\EhailProvisioner;
use Dot\Connect\Events\ConnectEventReceived;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Jetstream\Http\Middleware\AuthenticateSession;
use Livewire\Livewire;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;
use Tests\Concerns\BusinessFixtures;
use Tests\Concerns\FleetFixtures;
use Tests\TestCase;

/**
 * R-81: with Dot Connect on, a person's companies and roles in Dot.Ehail follow InfoDot at sign-in and while they
 * work in the fleet or business back office, and InfoDot's changes arrive as events that make this app ask InfoDot
 * again. Joining and leaving both go through the sync the older sign-in uses (SyncTeamsFromInfoDot), so a company is
 * left exactly one way and its owner never is.
 *
 * Safety first: a ride's pages, booking, the driver's trip, polls and heartbeat, location pings, live tracking, SOS,
 * paying, the webhook and trip-share links never follow, whoever is signed in; a person with a trip in progress and a
 * driver who is online are left alone even in the back office; and nothing about a ride, a payment, earnings, a
 * vehicle, a driver record, a fleet's managers or a business account's members changes when someone leaves a company.
 * With Connect off (the default) nothing is read and nothing changes.
 */
class ConnectBusinessContextTest extends TestCase
{
    use BusinessFixtures;
    use FleetFixtures;
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const COLLEAGUE = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const GLOBEX = '22222222-2222-4222-8222-222222222222';

    /** The only tables a change of company may touch. Every other table is compared before and after. */
    private const COMPANY_TABLES = ['teams', 'team_user', 'users', 'dotconnect_events', 'migrations', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs'];

    private FakeHub $hub;

    /** A person whose account is linked to InfoDot, and who owns a fleet here (so the fleet back office opens). */
    private User $user;

    private Fleet $fleet;

    /** @var list<string> every statement that changed the database while counting */
    private array $writes = [];

    private bool $counting = false;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            // The older company check is not what is tested here.
            'ecosystem.infodot.entitlement_check' => false,
            'ecosystem.infodot.platform' => 'ehail',
            'ecosystem.infodot.secret' => Str::random(40),
            'ecosystem.infodot.redeem_url' => 'https://infodot.test/api/ecosystem/redeem',
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'ehail',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);

        $this->hub = (new FakeHub)->install();
        // Anything else this app asks another host gets no answer, and nothing leaves the machine.
        Http::fake(['*' => Http::response('', 503)]);

        DB::listen(function ($query): void {
            if ($this->counting && preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
                $this->writes[] = str_replace('`', '"', $query->sql);
            }
        });

        $this->user = User::factory()->withPersonalTeam()->create(['name' => 'Ada Fleetowner']);
        $this->user->forceFill(['infodot_user_uuid' => self::PERSON])->save();
        $this->fleet = $this->fleetOwnedBy($this->user);
    }

    // ---- helpers ---------------------------------------------------------------------------------

    /**
     * One company in InfoDot's answer about a person.
     *
     * @return array<string, mixed>
     */
    private function company(string $uuid, string $name, string $role, bool $allowed = true, bool $personal = false): array
    {
        return [
            'uuid' => $uuid, 'name' => $name, 'personal' => $personal, 'role' => $role, 'infodot_role' => $role === 'editor' ? 'member' : $role,
            'access' => ['allowed' => $allowed, 'reason' => $allowed ? null : 'not_activated'],
        ];
    }

    /**
     * What InfoDot says about a person from now on.
     *
     * @param  list<array<string, mixed>>  $companies
     */
    private function infodotSays(array $companies, ?string $active = null, string $status = 'active', string $person = self::PERSON): void
    {
        $this->hub->people[$person] = [
            'contract' => 1,
            'platform' => 'ehail',
            'person' => ['uuid' => $person, 'status' => $status, 'name' => 'Ada'],
            'active_company_uuid' => $active,
            'companies' => $status === 'active' ? $companies : [],
        ];
    }

    /** The person opens the fleet back office. */
    private function open(?User $as = null): TestResponse
    {
        return $this->actingAs(($as ?? $this->user)->fresh())->get(route('fleet.home'));
    }

    /** A company that already exists here, owned by someone else, with the person in it. */
    private function memberOf(string $uuid, string $name, string $role = 'editor', ?User $owner = null, ?User $member = null): Team
    {
        $team = Team::forceCreate(['user_id' => ($owner ?? User::factory()->withPersonalTeam()->create())->id, 'name' => $name, 'personal_team' => false, 'infodot_team_uuid' => $uuid]);
        $team->users()->attach(($member ?? $this->user)->id, ['role' => $role]);

        return $team;
    }

    private function role(Team $team, ?User $user = null): ?string
    {
        return DB::table('team_user')->where('team_id', $team->id)->where('user_id', ($user ?? $this->user)->id)->value('role');
    }

    /** Another person linked to InfoDot. */
    private function linked(User $user, string $uuid = self::COLLEAGUE): User
    {
        $user->forceFill(['infodot_user_uuid' => $uuid])->save();

        return $user->fresh();
    }

    /**
     * Everything this app holds apart from companies and their memberships, one hash per table: rides, payments,
     * earnings, payouts, vehicles, driver records, documents, ratings, safety records, fleets and their managers,
     * business accounts and their members, and the rest. Rows are put in order here, by their own content: not every
     * table has an id column, and nothing here depends on the database's own order.
     *
     * @return array<string, string>
     */
    private function books(): array
    {
        $state = [];

        foreach (Schema::getTables() as $table) {
            $name = (string) $table['name'];

            if (in_array($name, self::COMPANY_TABLES, true)) {
                continue;
            }

            $rows = DB::table($name)->get()->map(fn (object $row): string => (string) json_encode($row))->sort()->values()->all();
            $state[$name] = count($rows).':'.hash('sha256', (string) json_encode($rows));
        }

        return $state;
    }

    /** Every Dot Connect cache key read or written while $work ran. */
    private function connectCacheKeys(callable $work): array
    {
        $keys = [];
        $note = function ($event) use (&$keys): void {
            if (str_starts_with($event->key, 'dotconnect:')) {
                $keys[] = $event->key;
            }
        };
        Event::listen([CacheHit::class, CacheMissed::class, KeyWritten::class], $note);
        $work();

        return $keys;
    }

    /** @param  array<string, mixed>  $data */
    private function deliverEvent(string $type, ?string $company, ?string $person, array $data = [], ?string $id = null): TestResponse
    {
        return $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'ehail']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', [
                'id' => $id ?? (string) Str::uuid(), 'type' => $type, 'version' => 1, 'sequence' => (int) (microtime(true) * 1_000_000),
                'company_uuid' => $company, 'person_uuid' => $person, 'occurred_at' => now()->toIso8601String(), 'data' => $data,
            ]);
    }

    /** @return list<string> the statements that removed a membership row while $work ran */
    private function membershipRemovals(callable $work): array
    {
        $this->writes = [];
        $this->counting = true;
        $work();
        $this->counting = false;

        return array_values(array_filter($this->writes, fn (string $sql) => preg_match('/^\s*delete from "team_user"/i', $sql) === 1));
    }

    /** A Livewire component's snapshot on a page, as the browser holds it. */
    private function wireSnapshot(TestResponse $page, string $name): string
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $all);

        foreach ($all[1] as $candidate) {
            $decoded = html_entity_decode($candidate, ENT_QUOTES);

            if ((json_decode($decoded, true)['memo']['name'] ?? null) === $name) {
                return $decoded;
            }
        }

        $this->fail("the {$name} component is not on the page");
    }

    /** A real Livewire update request, as the browser sends it (Livewire's own test harness skips the HTTP middleware). */
    private function wire(string $snapshot, string $method): TestResponse
    {
        return $this->postJson(Livewire::getUpdateUri(), ['components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => [['path' => '', 'method' => $method, 'params' => []]],
        ]]], ['X-Livewire' => 'true']);
    }

    /** A request that reached the app as the signed-in person: never a sign-in answer. */
    private function assertStillServed(TestResponse $response, string $what): void
    {
        $this->assertNotSame(401, $response->getStatusCode(), $what);
        $this->assertNotSame(419, $response->getStatusCode(), $what);
        $this->assertStringNotContainsString('/login', (string) $response->headers->get('Location'), $what);
    }

    // ---- off by default --------------------------------------------------------------------------

    public function test_the_switch_is_off_by_default_and_ehail_names_itself_as_it_already_does_with_infodot(): void
    {
        $shipped = require base_path('packages/dot-connect/config/dotconnect.php');
        $own = require config_path('dotconnect.php');

        $this->assertFalse($shipped['enabled']);
        $this->assertArrayNotHasKey('enabled', $own);
        $this->assertSame('ehail', $own['platform']);
        $this->assertStringContainsString('DOTCONNECT_ENABLED=false', (string) file_get_contents(base_path('.env.example')));
        // The package's own default stands: the one route that reports the business chosen here is Jetstream's company switch.
        $this->assertSame(['current-team.update'], (array) config('dotconnect.business_choice.routes', []));
    }

    public function test_with_connect_off_infodot_is_never_asked_and_events_are_not_received(): void
    {
        config(['dotconnect.enabled' => false]);
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');
        [$account] = $this->businessAccount(admin: $this->user);

        $keys = $this->connectCacheKeys(function (): void {
            $this->open()->assertOk();
            $this->actingAs($this->user->fresh())->get(route('business.people'))->assertOk();
            $this->actingAs($this->user->fresh())->post(route('business.departments.store'), ['name' => 'Sales'])->assertRedirect();
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertAuthenticated('web');
        $this->assertSame(1, BusinessDepartment::where('business_account_id', $account->id)->count());
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertNotFound();
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertFalse(Cache::has('dotconnect:applied:'.$this->user->id));
    }

    public function test_with_connect_off_the_central_sign_in_reads_no_context_and_joins_no_company(): void
    {
        config(['dotconnect.enabled' => false]);
        Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')], self::ACME);
        $before = $this->user->fresh()->getAttributes();

        $keys = $this->connectCacheKeys(function (): void {
            $this->membershipRemovals(fn () => app(EhailProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]));
        });

        $this->assertSame([], $keys);
        $this->assertSame(0, $this->hub->hits['context']);
        $this->assertSame(0, $this->user->fresh()->teams()->count());
        // As before this change: with nothing new from InfoDot about the name or email, the sign-in hook writes nothing.
        $this->assertSame([], $this->writes);
        $this->assertSame($before, $this->user->fresh()->getAttributes());
    }

    public function test_an_account_not_linked_to_infodot_is_left_alone(): void
    {
        $local = User::factory()->withPersonalTeam()->create();
        $this->fleetOwnedBy($local, name: 'Local Cabs');

        $keys = $this->connectCacheKeys(fn () => $this->open($local)->assertOk());

        $this->assertSame([], $keys);
        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_guest_is_left_alone(): void
    {
        $this->get(route('fleet.home'))->assertRedirect(route('login'));
        $this->get(route('business.people'))->assertRedirect(route('login'));
        $this->get(route('login'))->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_person_infodot_does_not_know_is_left_alone(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->open()->assertOk();

        $this->assertSame(1, $this->hub->hits['context']);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertAuthenticated('web');
    }

    // ---- where it sits -----------------------------------------------------------------------------

    public function test_the_follow_sits_on_the_back_office_only_and_runs_just_ahead_of_the_company_check(): void
    {
        $router = app('router');

        // In no middleware group and not global: a ride, a trip, a ping and the webhook are in the web group.
        foreach ($router->getMiddlewareGroups() as $group => $members) {
            $this->assertNotContains(FollowBusinessContext::class, $members, $group);
        }
        $this->assertNotContains(FollowBusinessContext::class, app(Kernel::class)->getGlobalMiddleware());
        $this->assertNotContains(FollowBusinessContext::class, (array) config('jetstream.middleware'));
        // Not a Livewire persistent middleware either: the bell is on every page, trip screens included.
        $this->assertNotContains(FollowBusinessContext::class, app(PersistentMiddleware::class)->getPersistentMiddleware());

        $desk = [];

        foreach ($router->getRoutes() as $route) {
            // The middleware exactly as the router runs it: groups opened, priorities applied.
            $stack = $router->gatherRouteMiddleware($route);
            $name = (string) $route->getName();
            $isDesk = $name !== '' && Str::is(FollowBusinessContext::DESK, $name);

            // Every back-office route carries the follow, and no other route in the application does.
            $this->assertSame($isDesk, in_array(FollowBusinessContext::class, $stack, true), $route->uri().' ('.$name.')');

            if (! $isDesk) {
                continue;
            }

            $desk[] = $name;
            $at = array_search(FollowBusinessContext::class, $stack, true);
            // Directly ahead of the company check, and after the person is known and their email is verified.
            $this->assertSame(EnsureCompanyEntitled::class, $stack[$at + 1] ?? null, $name);
            $this->assertSame(EnsureEmailIsVerified::class, $stack[$at - 1] ?? null, $name);
            $this->assertLessThan($at, array_search(Authenticate::class.':sanctum', $stack, true), $name);
            $this->assertLessThan($at, array_search(AuthenticateSession::class, $stack, true), $name);
            $this->assertMatchesRegularExpression('#^(fleet|business)(/|$)#', $route->uri());
            $this->assertNotContains('App\Http\Middleware\EnsurePlatformOperator', $stack, $name);
        }

        sort($desk);
        $this->assertSame([
            'business.departments.destroy', 'business.departments.store', 'business.departments.update',
            'business.people', 'business.people.destroy', 'business.people.invite', 'business.people.update',
            'business.policies', 'business.policies.store', 'business.policies.update',
            'business.settings', 'business.settings.update',
            'fleet.alerts', 'fleet.documents', 'fleet.drivers', 'fleet.drivers.show', 'fleet.home', 'fleet.maintenance',
            'fleet.settings', 'fleet.settings.managers.destroy', 'fleet.settings.managers.store', 'fleet.settings.managers.update',
            'fleet.settings.update', 'fleet.vehicles', 'fleet.vehicles.create', 'fleet.vehicles.show',
        ], $desk);
    }

    public function test_rides_trips_location_safety_dispatch_money_booking_and_vetting_routes_do_not_carry_the_follow(): void
    {
        $router = app('router');
        $carried = 0;

        foreach ($router->getRoutes() as $route) {
            $name = (string) $route->getName();
            $uri = $route->uri();

            $sensitive = Str::is([
                'rides.*', 'ride.*', 'drive.*', 'drivers.*', 'geo.*', 'safety.*', 'verification.*', 'money.*', 'pricing.*', 'ehail.*', 'ops.*',
                'operator.*', 'support.*', 'trip-share.*', 'paystack.webhook', 'dashboard', 'fleet.register*', 'fleet.applications.*',
                'fleet.vehicles.*.*', 'fleet.vehicles.store', 'fleet.vehicles.update', 'fleet.vehicles.retire', 'fleet.vehicles.reinstate',
                'fleet.vehicles.assign', 'fleet.vehicles.unassign', 'fleet.vehicles.out-of-service', 'fleet.vehicles.back-in-service',
                'fleet.trips', 'fleet.earnings*', 'fleet.ops.*', 'fleets.*', 'business.home', 'business.apply', 'business.switch',
                'business.invitations.*', 'business.approvals*', 'business.book', 'business.api.*', 'business.trips*', 'business.invoices*',
                'business.statements.*', 'business.settings.billing', 'ops.business*', 'current-team.update', 'teams.*', 'profile.show',
                'login', 'logout', 'ecosystem.auth', 'sign-in', 'sign-in-again', 'dotconnect.*', 'default.livewire.update', 'account.*',
            ], $name) || Str::is(['up', 'up/*', 'broadcasting/auth', '/', 'livewire/*', 'sso/*', 't/*', 'webhooks/*', 'api/*'], $uri);

            if ($sensitive) {
                $carried++;
                $this->assertNotContains(FollowBusinessContext::class, $router->gatherRouteMiddleware($route), $uri.' ('.$name.')');
            }
        }

        // The patterns are not vacuous: they name the great majority of the application.
        $this->assertGreaterThan(350, $carried);

        foreach ([
            'rides.store', 'rides.show', 'rides.accept', 'rides.advance', 'rides.pay', 'rides.pay.callback', 'ehail.dispatch.rides.store',
            'ehail.dispatch.rides.feed', 'ehail.dispatch.driver.heartbeat', 'ehail.dispatch.driver.sync', 'ehail.dispatch.driver.online',
            'ehail.dispatch.driver.offline', 'ehail.dispatch.offers.accept', 'geo.driver.location', 'geo.rides.driver-location',
            'safety.rides.sos', 'safety.incidents.location', 'money.rides.pay-now', 'money.driver.cash-received', 'money.wallet',
            'paystack.webhook', 'trip-share.show', 'trip-share.status', 'business.book', 'business.api.prepare', 'business.approvals.approve',
            'fleet.applications.approve', 'fleet.vehicles.out-of-service', 'fleet.vehicles.assign', 'fleet.trips', 'fleet.earnings',
            'fleet.register.store', 'drivers.toggle-online', 'dashboard', 'dotconnect.events',
        ] as $name) {
            $route = $router->getRoutes()->getByName($name);

            $this->assertNotNull($route, $name);
            $this->assertNotContains(FollowBusinessContext::class, $router->gatherRouteMiddleware($route), $name);
        }
    }

    public function test_even_if_it_were_put_on_a_riders_a_drivers_a_safety_or_a_payment_route_it_would_do_nothing_there(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');
        $this->actingAs($this->user->fresh());

        $keys = $this->connectCacheKeys(function (): void {
            $this->writes = [];
            $this->counting = true;

            foreach ([
                'rides.show' => 'GET', 'rides.store' => 'POST', 'rides.advance' => 'PATCH', 'ehail.dispatch.rides.feed' => 'GET',
                'ehail.dispatch.driver.heartbeat' => 'POST', 'ehail.dispatch.driver.sync' => 'POST', 'ehail.dispatch.offers.accept' => 'POST',
                'geo.driver.location' => 'POST', 'geo.rides.driver-location' => 'GET', 'safety.rides.sos' => 'POST',
                'safety.incidents.location' => 'POST', 'money.rides.pay-now' => 'POST', 'rides.pay.callback' => 'GET',
                'money.driver.cash-received' => 'POST', 'paystack.webhook' => 'POST', 'trip-share.show' => 'GET',
                'business.book' => 'GET', 'business.api.prepare' => 'POST', 'business.approvals.approve' => 'POST', 'business.home' => 'GET',
                'fleet.applications.approve' => 'POST', 'fleet.vehicles.out-of-service' => 'POST', 'fleet.vehicles.assign' => 'POST',
                'fleet.trips' => 'GET', 'fleet.earnings' => 'GET', 'fleet.register.store' => 'POST', 'drivers.toggle-online' => 'PATCH',
                'dashboard' => 'GET', 'current-team.update' => 'PUT', 'default.livewire.update' => 'POST',
            ] as $name => $method) {
                $route = app('router')->getRoutes()->getByName($name);
                $this->assertNotNull($route, $name);
                $request = Request::create('/'.preg_replace('/\{\w+\??\}/', '1', $route->uri()), $method);
                $request->setLaravelSession(app('session.store'));
                $request->setRouteResolver(fn () => $route);

                $response = app(FollowBusinessContext::class)->handle($request, fn () => response('carried on'));

                $this->assertSame('carried on', $response->getContent(), $name);
            }

            $this->counting = false;
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->writes);
        $this->assertSame([], $this->hub->requests);
        $this->assertAuthenticated('web');
    }

    // ---- following InfoDot in the back office ----------------------------------------------------

    public function test_a_company_the_person_owns_in_infodot_appears_here_without_a_new_sign_in(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner')], self::ACME);

        $this->open()->assertOk();

        $team = Team::where('infodot_team_uuid', self::ACME)->first();
        $this->assertNotNull($team);
        $this->assertSame($this->user->id, $team->user_id);
        // During a session the person stays in the workspace they are working in.
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
    }

    public function test_someone_added_to_an_existing_company_joins_it_with_the_role_infodot_gives(): void
    {
        $team = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')]);

        $this->open()->assertOk();

        $this->assertSame('admin', $this->role($team));
    }

    public function test_an_ordinary_member_never_creates_someone_elses_company(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
    }

    public function test_a_company_that_may_not_use_ehail_is_not_created_and_keeps_its_members_where_they_are(): void
    {
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->user->switchTeam($globex);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner', allowed: false), $this->company(self::GLOBEX, 'Globex', 'admin', allowed: false)]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
        $this->assertSame('editor', $this->role($globex));
        // Nobody is moved during a session: the company check says what happened to this workspace.
        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
    }

    public function test_someone_removed_in_infodot_loses_the_company_within_a_minute_and_lands_in_their_own_workspace(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);

        $this->infodotSays([]);
        $this->travel(61)->seconds();
        // The back office still opens: the fleet is the person's own, whatever company they were in.
        $this->open()->assertOk()->assertSee('Soweto Cabs');

        $person = $this->user->fresh();
        $this->assertFalse($person->belongsToTeam($team));
        $this->assertTrue($person->currentTeam->personal_team);
        $this->assertAuthenticated('web');
    }

    public function test_a_removal_goes_through_the_sign_in_syncs_own_revocation_exactly_once(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->infodotSays([$this->company(self::GLOBEX, 'Globex', 'editor')]);

        // The sync is the only thing asked to change a membership, and it is asked once for one answer.
        $calls = 0;
        $sync = app(SyncTeamsFromInfoDot::class);
        $this->app->bind(SyncTeamsFromInfoDot::class, function () use (&$calls, $sync) {
            return new class($calls, $sync) extends SyncTeamsFromInfoDot
            {
                public function __construct(private int &$calls, private SyncTeamsFromInfoDot $real) {}

                public function __invoke(User $user, array $identity, bool $followActive = true): void
                {
                    $this->calls++;
                    ($this->real)($user, $identity, $followActive);
                }
            };
        });

        $removals = $this->membershipRemovals(function (): void {
            $this->open()->assertOk();
            $this->open()->assertOk();
            $this->travel(61)->seconds();
            $this->open()->assertOk();
        });

        $this->assertSame(1, $calls);
        $this->assertCount(1, $removals);
        $this->assertFalse($this->user->fresh()->belongsToTeam($acme));
        $this->assertTrue($this->user->fresh()->belongsToTeam($globex));
        // Nothing but the membership goes: the company, its link to InfoDot and its other people stay.
        $this->assertSame(self::ACME, $acme->fresh()->infodot_team_uuid);
    }

    public function test_a_company_the_person_owns_here_is_never_left(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->user->switchTeam($team);
        $this->infodotSays([]);
        // The sync's own words for it: the existing path was taken, and it refused.
        $refusals = [];
        Log::listen(function ($logged) use (&$refusals): void {
            if ($logged->message === 'InfoDot no longer lists a company this person owns locally.') {
                $refusals[] = $logged->context;
            }
        });

        $removals = $this->membershipRemovals(function (): void {
            $this->open()->assertOk();
            $this->open()->assertOk();
        });

        $this->assertSame([], $removals);
        $this->assertSame([['team_id' => $team->id, 'user_id' => $this->user->id]], $refusals);
        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
    }

    public function test_a_role_changed_in_infodot_is_followed_and_an_unknown_role_gets_the_least_this_app_has(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme', 'admin');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'something_new')]);
        $expected = (new \ReflectionMethod(SyncTeamsFromInfoDot::class, 'localRole'))->invoke(app(SyncTeamsFromInfoDot::class), 'something_new');

        $this->open()->assertOk();

        $this->assertNotSame('admin', $this->role($team));
        $this->assertSame($expected, $this->role($team));
    }

    public function test_a_renamed_company_is_renamed_here(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme Holdings', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_the_business_back_office_follows_too_and_a_change_made_there_is_still_saved(): void
    {
        [$account] = $this->businessAccount(admin: $this->user);
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->actingAs($this->user->fresh())->get(route('business.people'))->assertOk();
        $this->assertSame(1, $this->hub->hits['context']);

        $this->infodotSays([]);
        $this->travel(61)->seconds();
        $this->actingAs($this->user->fresh())->post(route('business.departments.store'), ['name' => 'Sales'])->assertRedirect();

        // The follow came first, and the department was saved in the person's business account as it always is: a
        // business account's people are its own records, not the company's.
        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        $this->assertSame(1, BusinessDepartment::where('business_account_id', $account->id)->where('name', 'Sales')->count());
        $this->assertSame(BusinessMember::ACTIVE, BusinessMember::where('business_account_id', $account->id)->where('user_id', $this->user->id)->value('status'));
    }

    public function test_infodot_is_asked_once_a_minute_and_an_unchanged_answer_is_not_applied_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();
        $this->open()->assertOk();
        $this->actingAs($this->user->fresh())->get(route('fleet.vehicles'))->assertOk();
        $this->assertSame(1, $this->hub->hits['context']);

        // A change made here by hand survives an unchanged answer: the sync did not run again.
        $team->users()->updateExistingPivot($this->user->id, ['role' => 'admin']);
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $this->assertSame(2, $this->hub->hits['context']);
        $this->assertSame('admin', $this->role($team));
    }

    public function test_an_unchanged_answer_writes_nothing_to_the_database_or_the_session(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();
        $session = session()->all();

        // The page's own writes, with Connect out of the way...
        config(['dotconnect.enabled' => false]);
        $this->writes = [];
        $this->counting = true;
        $this->open()->assertOk();
        $without = $this->writes;

        // ...and the same page with Connect following an answer it has already applied.
        config(['dotconnect.enabled' => true]);
        $this->writes = [];
        $keys = $this->connectCacheKeys(fn () => $this->open()->assertOk());
        $this->counting = false;

        $this->assertSame($without, $this->writes);
        $this->assertSame($session, session()->all());
        $this->assertSame(1, $this->hub->hits['context']);
        // Three reads and no write: the person's "unreachable" mark, the package's copy of the answer, the fingerprint applied last.
        $this->assertCount(3, $keys);
        $this->assertContains(FollowBusinessContext::unreachableKey($this->user), $keys);
        $this->assertContains('dotconnect:applied:'.$this->user->id, $keys);
    }

    public function test_the_follow_never_touches_what_the_older_sign_in_remembered_about_the_personal_workspace(): void
    {
        $this->infodotSays([$this->company('99999999-9999-4999-8999-999999999999', 'Ada', 'owner', allowed: false, personal: true)]);

        // A refused personal workspace is the company check's word at the older sign-in. Following InfoDot in the back
        // office must never set it: it would close a rider's own pages, booking included.
        $this->open()->assertOk()->assertSessionMissing(EnsureCompanyEntitled::PERSONAL);
        $this->withSession([EnsureCompanyEntitled::PERSONAL => true])->actingAs($this->user->fresh())->get(route('fleet.home'))
            ->assertSessionHas(EnsureCompanyEntitled::PERSONAL, true);
    }

    public function test_when_infodot_cannot_be_reached_the_person_carries_on_and_it_is_logged_once_a_minute(): void
    {
        [$account] = $this->businessAccount(admin: $this->user);
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->hub->down = true;
        $warnings = 0;
        Log::listen(function ($logged) use (&$warnings): void {
            $warnings += $logged->level === 'warning' && str_starts_with($logged->message, 'Dot Connect: the business context could not be read') ? 1 : 0;
        });

        $this->open()->assertOk();
        $this->open()->assertOk();
        // Work is not held up either: a department is saved while InfoDot is away.
        $this->actingAs($this->user->fresh())->post(route('business.departments.store'), ['name' => 'Sales'])->assertRedirect();

        // One attempt and one line, not one per request.
        $this->assertCount(1, $this->hub->requests);
        $this->assertSame(1, $warnings);
        $this->assertSame(1, BusinessDepartment::where('business_account_id', $account->id)->count());

        $this->travel(20)->minutes();
        $this->open()->assertOk();

        $this->assertCount(2, $this->hub->requests);
        $person = $this->user->fresh();
        $this->assertTrue($person->belongsToTeam($team));
        $this->assertSame($team->id, $person->current_team_id);
        $this->assertAuthenticated('web');
    }

    public function test_once_infodot_is_back_its_answer_is_followed_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;
        $this->open()->assertOk();

        $this->hub->down = false;
        $this->infodotSays([]);
        $this->open()->assertOk();
        $this->assertTrue($this->user->fresh()->belongsToTeam($team), 'InfoDot is left alone for a minute after it could not be reached');

        $this->travel(FollowBusinessContext::UNREACHABLE_SECONDS + 1)->seconds();
        $this->open()->assertOk();

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_person_infodot_has_suspended_is_signed_out_of_the_back_office_and_nothing_is_changed(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        [$driver, $profile] = $this->fleetDriver($this->fleet);
        $vehicle = $this->giveVehicle($this->fleet, $this->fleetVehicle($this->fleet), $profile);
        // One of the fleet's drivers is on a trip right now.
        $trip = $this->makeRide(['driver_id' => $driver->id, 'vehicle_id' => $vehicle->id, 'status' => 'in_progress', 'accepted_at' => now(), 'started_at' => now()]);
        $this->infodotSays([], null, 'suspended');
        $books = $this->books();

        $this->open()->assertRedirect(route('login'));

        $this->assertGuest('web');
        $this->assertTrue($this->user->fresh()->belongsToTeam($team), 'suspension ends the session, it does not rewrite the company');

        // An action is stopped before it runs. (A new browser session each time: the guard this test process holds
        // still remembers the sign-out above.)
        foreach ([
            ['patch', route('fleet.settings.update'), ['name' => 'Changed Cabs']],
            ['post', route('fleet.settings.managers.store'), ['email' => 'someone@example.test', 'scopes' => ['drivers']]],
        ] as [$method, $url, $data]) {
            Auth::forgetGuards();
            $this->actingAs($this->user->fresh(), 'web')->{$method}($url, $data)->assertRedirect(route('login'));
        }

        Auth::forgetGuards();
        $this->actingAs($this->user->fresh(), 'web')->getJson(route('fleet.drivers'))->assertUnauthorized();

        // The fleet, its driver, the vehicle and the trip under way are exactly as they were; only the owner's own
        // session ended.
        $this->assertSame($books, $this->books());
        $this->assertSame('Soweto Cabs', $this->fleet->fresh()->name);
        $this->assertSame('in_progress', $trip->fresh()->status);
        $this->assertSame($driver->id, $trip->fresh()->driver_id);
        // The driver, who has nothing to do with InfoDot's word about the owner, carries on with the trip.
        Auth::forgetGuards();
        $this->actingAs($driver->fresh(), 'web')->get(route('rides.show', $trip))->assertOk();
    }

    public function test_a_request_with_an_api_token_does_not_follow(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $keys = $this->connectCacheKeys(fn () => $this->actingAs($this->user->fresh())->withToken('not-a-browser')->get(route('fleet.home'))->assertOk());

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_livewire_call_from_a_back_office_page_does_not_follow(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();
        // The bell is the app's Livewire component (the back-office pages carry none of their own). Its update goes to
        // Livewire's one endpoint, whichever page it was rendered on.
        $bell = $this->wireSnapshot($this->actingAs($this->user->fresh())->get(route('dashboard'))->assertOk(), 'notification-bell');
        $this->infodotSays([], null, 'suspended'); // a followed request would sign the person out
        $this->travel(61)->seconds();

        $keys = $this->connectCacheKeys(fn () => $this->actingAs($this->user->fresh())->wire($bell, 'markAllAsRead')->assertOk());

        $this->assertSame([], $keys, 'no cache read or write');
        $this->assertSame(1, $this->hub->hits['context']);
        $this->assertAuthenticated('web');
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    // ---- safety: riders, drivers, live trips, location, emergencies and payments ------------------

    public function test_a_rider_and_a_driver_on_a_live_trip_do_no_connect_work_on_any_trip_path_even_when_suspended_at_infodot(): void
    {
        // Both people are members of a company InfoDot no longer lists AND are suspended there: a followed request
        // would remove them or sign them out. InfoDot is asked nothing, so it could be down for all a trip cares.
        [$ride, $passenger, $driver] = $this->makeActiveRide('in_progress');
        $passenger = $this->linked($passenger, self::PERSON.'1');
        $driver = $this->linked($driver, self::COLLEAGUE);
        $team = $this->memberOf(self::ACME, 'Acme', member: $passenger);
        $team->users()->attach($driver->id, ['role' => 'editor']);
        $this->infodotSays([], null, 'suspended', self::PERSON.'1');
        $this->infodotSays([], null, 'suspended', self::COLLEAGUE);
        $this->hub->down = true;
        $served = 0;

        $keys = $this->connectCacheKeys(function () use ($ride, $passenger, $driver, &$served): void {
            // The rider: the ride's page, its live feed, live tracking, the safety page, SOS, sharing the trip, paying.
            $this->actingAs($passenger->fresh());
            $this->get(route('dashboard'))->assertOk();
            $this->get(route('rides.show', $ride))->assertOk();
            foreach ([
                ['get', route('ehail.dispatch.rides.feed', $ride)], ['get', route('geo.rides.driver-location', $ride)],
                ['get', route('safety.rides.show', $ride)], ['post', route('safety.rides.sos', $ride)],
                ['post', route('safety.rides.shares.store', $ride)], ['post', route('money.rides.pay-now', $ride)],
                ['get', route('rides.pay.callback', $ride)], ['get', route('ride.api.rides.overview', $ride)],
                ['post', route('ehail.dispatch.rides.cancel', $ride)], ['get', route('rides.create')], ['post', route('ehail.dispatch.rides.store')],
            ] as [$method, $url]) {
                $this->assertStillServed($this->{$method.'Json'}($url), $method.' '.$url);
                $served++;
            }

            // The driver: the poll, the heartbeat, a location ping, the trip's stages, cash received, going offline.
            $this->actingAs($driver->fresh());
            $this->get(route('rides.show', $ride))->assertOk();
            foreach ([
                ['get', route('ehail.dispatch.driver.feed')], ['post', route('ehail.dispatch.driver.sync')],
                ['post', route('ehail.dispatch.driver.heartbeat'), ['lat' => -33.92, 'lng' => 18.42]],
                ['post', route('geo.driver.location'), ['lat' => -33.92, 'lng' => 18.42]],
                ['patch', route('rides.advance', $ride)], ['post', route('ehail.dispatch.driver.rides.stage', [$ride, 'complete'])],
                ['post', route('money.driver.cash-received', $ride)], ['post', route('safety.rides.sos', $ride)],
                ['post', route('ehail.dispatch.driver.offline')], ['post', route('ehail.dispatch.driver.online')],
            ] as $step) {
                [$method, $url] = $step;
                $this->assertStillServed($this->{$method.'Json'}($url, $step[2] ?? []), $method.' '.$url);
                $served++;
            }

            // The bell on a trip screen (a Livewire call).
            $bell = $this->wireSnapshot($this->get(route('dashboard'))->assertOk(), 'notification-bell');
            $this->assertStillServed($this->wire($bell, 'markAllAsRead'), 'the bell');
            $this->get('/up')->assertOk();
        });

        $this->assertSame(21, $served);
        $this->assertSame([], $keys, 'no Dot Connect cache read or write');
        $this->assertSame([], $this->hub->requests, 'InfoDot was never asked');
        $this->assertAuthenticated('web');
        $this->assertTrue($passenger->fresh()->belongsToTeam($team));
        $this->assertTrue($driver->fresh()->belongsToTeam($team));
    }

    public function test_a_person_with_a_trip_in_progress_is_left_alone_in_the_back_office_too_and_never_signed_out(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');
        $other = User::factory()->withPersonalTeam()->create();

        foreach (['requested' => 'passenger', 'searching' => 'passenger', 'driver_assigned' => 'driver', 'driver_arriving' => 'passenger', 'driver_arrived' => 'driver', 'in_progress' => 'driver'] as $status => $as) {
            $ride = $this->makeRide(['status' => $status, 'driver_id' => $as === 'driver' ? $this->user->id : (in_array($status, ['requested', 'searching'], true) ? null : $other->id)], $as === 'passenger' ? $this->user : $other);

            $keys = $this->connectCacheKeys(function (): void {
                $this->open()->assertOk();
                $this->actingAs($this->user->fresh())->get(route('fleet.settings'))->assertOk();
                $this->assertStillServed($this->actingAs($this->user->fresh())->patch(route('fleet.settings.update'), []), 'saving the fleet settings');
            });

            $this->assertSame([], $keys, $status);
            $this->assertSame([], $this->hub->requests, $status);
            $this->assertAuthenticated('web');
            $ride->forceFill(['status' => 'completed'])->save();
        }

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));

        // Once no trip is in progress the back office follows again, and InfoDot's suspension ends the session there.
        $this->open()->assertRedirect(route('login'));
        $this->assertGuest('web');
    }

    public function test_a_driver_who_is_online_is_left_alone_in_the_back_office_until_they_go_offline(): void
    {
        // An owner-driver: the fleet is theirs and they drive for it. They are online and may be offered a ride.
        $this->user->forceFill(['infodot_user_uuid' => null])->save();
        $driver = $this->linked($this->onlineDriverAt(...self::PICKUP));
        $this->fleetOwnedBy($driver, name: 'Owner Driver Cabs');
        $team = $this->memberOf(self::ACME, 'Acme', member: $driver);
        $this->infodotSays([], null, 'suspended', self::COLLEAGUE);
        $this->assertTrue(FollowBusinessContext::onDuty($driver));

        $keys = $this->connectCacheKeys(fn () => $this->open($driver)->assertOk());

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertAuthenticated('web');
        $this->assertTrue((bool) DriverProfile::withoutGlobalScope('user')->where('user_id', $driver->id)->value('is_online'));

        // Off duty, the back office follows.
        app(AvailabilityService::class)->goOffline($driver);
        $this->assertFalse(FollowBusinessContext::onDuty($driver->fresh()));
        $this->open($driver)->assertRedirect(route('login'));
        $this->assertTrue($driver->fresh()->belongsToTeam($team), 'suspension ends the session, it does not rewrite the company');
    }

    public function test_on_duty_means_exactly_what_the_company_check_never_interrupts_plus_an_online_driver(): void
    {
        $other = User::factory()->withPersonalTeam()->create();
        $this->assertFalse(FollowBusinessContext::onDuty($this->user));

        foreach (RideStatus::cases() as $status) {
            $asPassenger = $this->makeRide(['status' => $status->value], $this->user);
            $this->assertSame($status->isActiveForPassenger(), FollowBusinessContext::onDuty($this->user), 'passenger: '.$status->value);
            $asPassenger->delete();

            $asDriver = $this->makeRide(['status' => $status->value, 'driver_id' => $this->user->id], $other);
            $this->assertSame($status->holdsDriver(), FollowBusinessContext::onDuty($this->user), 'driver: '.$status->value);
            $asDriver->delete();
        }

        // Someone else's trip protects nobody else.
        $this->makeRide(['status' => 'in_progress', 'driver_id' => $other->id], User::factory()->withPersonalTeam()->create());
        $this->assertFalse(FollowBusinessContext::onDuty($this->user));
    }

    public function test_a_browser_that_only_carries_a_remember_me_cookie_does_no_connect_work_on_the_public_pages(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');
        $this->user->forceFill(['remember_token' => Str::random(60)])->save();
        $recaller = $this->user->id.'|'.$this->user->remember_token.'|'.$this->user->password;
        $cookie = Auth::guard('web')->getRecallerName();

        $keys = $this->connectCacheKeys(function () use ($recaller, $cookie): void {
            $this->withCookie($cookie, $recaller)->get('/')->assertOk();
            $this->withCookie($cookie, $recaller)->get(route('cookies'))->assertOk();
            $this->withCookie($cookie, $recaller)->get(route('fares.calculator'))->assertOk();
            $this->withCookie($cookie, $recaller)->get(route('trip-share.show', 'no-such-token'))->assertNotFound();
            $this->withCookie($cookie, $recaller)->get(route('trip-share.status', 'no-such-token'))->assertNotFound();
            $this->withCookie($cookie, $recaller)->post(route('paystack.webhook'), [])->assertStatus(401);
            $this->withCookie($cookie, $recaller)->get(route('login'));
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_an_event_about_a_driver_on_a_live_trip_changes_their_company_only_and_the_trip_goes_on(): void
    {
        [$ride, $passenger, $driver] = $this->makeActiveRide('in_progress');
        $driver = $this->linked($driver);
        $team = $this->memberOf(self::ACME, 'Acme', member: $driver);
        $driver->switchTeam($team);
        $this->infodotSays([], person: self::COLLEAGUE);
        $books = $this->books();
        $this->actingAs($driver->fresh());
        $this->get(route('rides.show', $ride))->assertOk();

        $removals = $this->membershipRemovals(function (): void {
            $this->deliverEvent('member.removed', self::ACME, self::COLLEAGUE)->assertOk()->assertExactJson(['status' => 'accepted']);
        });
        $this->flushHeaders();

        // Exactly the membership went. The ride, its money, the driver's record and everything else are as they were.
        $this->assertCount(1, $removals);
        $this->assertFalse($driver->fresh()->belongsToTeam($team));
        $this->assertSame($books, $this->books());
        $this->assertSame(['in_progress', $driver->id, $passenger->id], [$ride->fresh()->status, $ride->fresh()->driver_id, $ride->fresh()->passenger_id]);

        // The driver's session is still theirs and the trip's screens still answer.
        $this->actingAs($driver->fresh());
        $this->get(route('rides.show', $ride))->assertOk();
        $this->assertStillServed($this->postJson(route('ehail.dispatch.driver.sync')), 'the poll');
        $this->assertAuthenticated('web');

        // The same event while InfoDot says the driver is suspended: nothing at all, and no session is ended.
        $this->infodotSays([], null, 'suspended', self::COLLEAGUE);
        $this->deliverEvent('member.removed', self::ACME, self::COLLEAGUE)->assertOk();
        $this->flushHeaders();
        $this->assertSame($books, $this->books());
        $this->actingAs($driver->fresh())->get(route('rides.show', $ride))->assertOk();
    }

    // ---- what leaving a company does, and does not, change ---------------------------------------

    public function test_someone_who_leaves_a_company_keeps_every_trip_fleet_role_business_role_vehicle_and_driver_record(): void
    {
        // A colleague in the owner's company who is also: a manager of the owner's fleet, one of its drivers with a
        // vehicle and a finished trip, a rider with a finished trip, and a traveller in a business account.
        [$colleague, $profile] = $this->fleetDriver($this->fleet, 'Thabo Mokoena');
        $colleague = $this->linked($colleague);
        $vehicle = $this->giveVehicle($this->fleet, $this->fleetVehicle($this->fleet), $profile);
        $manager = FleetMember::create(['fleet_id' => $this->fleet->id, 'user_id' => $colleague->id, 'role' => FleetMember::ROLE_MANAGER, 'scopes' => ['drivers', 'vehicles']]);
        $driven = $this->makeRide(['driver_id' => $colleague->id, 'vehicle_id' => $vehicle->id, 'status' => 'completed', 'final_fare' => 120, 'completed_at' => now()]);
        $ridden = $this->makeRide(['status' => 'completed', 'final_fare' => 95, 'completed_at' => now()], $colleague);
        [$account] = $this->businessAccount();
        $traveller = $this->member($account, BusinessMember::TRAVELLER, [], $colleague);
        $company = $this->memberOf(self::ACME, 'Acme', 'editor', owner: $this->user, member: $colleague);
        $colleague->switchTeam($company);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')], person: self::COLLEAGUE);
        $this->actingAs($colleague->fresh())->get(route('fleet.drivers'))->assertOk();
        $books = $this->books();

        // InfoDot stops listing them; they open the back office a minute later.
        $this->infodotSays([], person: self::COLLEAGUE);
        $this->travel(61)->seconds();
        $removals = $this->membershipRemovals(fn () => $this->actingAs($colleague->fresh())->get(route('fleet.drivers'))->assertOk()->assertSee('Thabo Mokoena'));

        // Exactly the membership went, and the company is still its owner's.
        $this->assertCount(1, $removals);
        $this->assertFalse($colleague->fresh()->belongsToTeam($company));
        $this->assertSame($this->user->id, $company->fresh()->user_id);
        $this->assertTrue($colleague->fresh()->currentTeam->personal_team);

        // Every other table is byte for byte what it was: rides, fares, payments, earnings, payouts, vehicles and who
        // may drive them, driver profiles and documents, ratings, the fleet's managers, the business account's members.
        $this->assertSame($books, $this->books());
        $this->assertNull($manager->fresh()->revoked_at);
        $this->assertSame(['drivers', 'vehicles'], $manager->fresh()->scopes);
        $this->assertSame([$this->fleet->id, 'approved'], [$profile->fresh()->fleet_id, $profile->fresh()->status]);
        $this->assertSame(BusinessMember::ACTIVE, $traveller->fresh()->status);
        $this->assertSame([$colleague->id, 'completed'], [$driven->fresh()->driver_id, $driven->fresh()->status]);
        $this->assertSame($colleague->id, $ridden->fresh()->passenger_id);

        // And they go on working exactly as before: the fleet they manage, their own trips, the business portal.
        $this->actingAs($colleague->fresh());
        $this->get(route('fleet.vehicles'))->assertOk();
        $this->get(route('rides.show', $ridden))->assertOk();
        $this->get(route('rides.show', $driven))->assertOk();
        $this->get(route('business.home'))->assertOk();
        $this->assertAuthenticated('web');
    }

    // ---- central sign-in -------------------------------------------------------------------------

    public function test_at_sign_in_the_person_joins_the_companies_infodot_lists_and_opens_in_the_one_they_are_working_in(): void
    {
        $acme = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $globex = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Globex', 'personal_team' => false, 'infodot_team_uuid' => self::GLOBEX]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor'), $this->company(self::GLOBEX, 'Globex', 'admin')], self::GLOBEX);

        app(EhailProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame('editor', $this->role($acme));
        $this->assertSame('admin', $this->role($globex));
        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
    }

    public function test_at_sign_in_the_answer_is_applied_even_when_it_is_the_one_applied_last(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')], self::ACME);
        $this->open()->assertOk();
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);

        app(EhailProvisioner::class)->afterSignIn($this->user->fresh(), ['sub' => self::PERSON]);

        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
    }

    public function test_sign_in_still_completes_when_infodot_cannot_be_asked(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;
        $warnings = 0;
        Log::listen(function ($logged) use (&$warnings): void {
            $warnings += $logged->level === 'warning' && $logged->message === 'Dot Connect: the business context could not be read at sign-in.' ? 1 : 0;
        });

        app(EhailProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame(1, $warnings);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
    }

    public function test_the_name_and_email_infodot_holds_are_still_copied_at_sign_in_as_before(): void
    {
        $this->infodotSays([]);

        app(EhailProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON, 'name' => 'Ada Renamed', 'email' => 'ada.renamed@example.test']);

        $this->assertSame(['Ada Renamed', 'ada.renamed@example.test'], [$this->user->fresh()->name, $this->user->fresh()->email]);
        $this->assertSame(1, $this->hub->hits['context']);
    }

    public function test_someone_who_signs_in_again_during_a_trip_or_while_online_is_not_held_up_by_infodot(): void
    {
        $acme = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')], self::ACME);
        $ride = $this->makeRide(['status' => 'in_progress', 'driver_id' => $this->user->id]);
        $before = $this->user->fresh()->current_team_id;

        $keys = $this->connectCacheKeys(fn () => app(EhailProvisioner::class)->afterSignIn($this->user->fresh(), ['sub' => self::PERSON]));

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertNull($this->role($acme));
        $this->assertSame($before, $this->user->fresh()->current_team_id);

        // The next sign-in after the trip does it.
        $ride->forceFill(['status' => 'completed'])->save();
        app(EhailProvisioner::class)->afterSignIn($this->user->fresh(), ['sub' => self::PERSON]);
        $this->assertSame('editor', $this->role($acme));
        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
    }

    public function test_a_rider_in_no_company_signs_in_and_nothing_of_theirs_is_changed(): void
    {
        $rider = $this->linked(User::factory()->withPersonalTeam()->create(), 'dddddddd-dddd-4ddd-8ddd-dddddddddddd');
        $this->makeRide(['status' => 'completed', 'final_fare' => 80, 'completed_at' => now()], $rider);
        $this->infodotSays([], person: 'dddddddd-dddd-4ddd-8ddd-dddddddddddd');
        // Their own workspace, already open (Jetstream opens it the first time the current team is read).
        $rider->switchTeam($rider->personalTeam());
        $workspace = $rider->fresh()->current_team_id;
        $books = $this->books();

        app(EhailProvisioner::class)->afterSignIn($rider->fresh(), ['sub' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd']);

        $this->assertSame($books, $this->books());
        $this->assertSame($workspace, $rider->fresh()->current_team_id);
        $this->assertSame(0, $rider->fresh()->teams()->count());
    }

    // ---- events from InfoDot ---------------------------------------------------------------------

    public function test_an_event_is_applied_once(): void
    {
        $listeners = Event::getRawListeners()[ConnectEventReceived::class] ?? [];

        $this->assertSame([ApplyConnectEvent::class.'@handle'], $listeners);
    }

    public function test_a_removal_event_asks_infodot_now_and_the_person_leaves_at_once(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();

        $this->infodotSays([]);
        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk()->assertExactJson(['status' => 'accepted']);

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
    }

    public function test_an_event_delivered_twice_is_applied_once(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);
        $id = (string) Str::uuid();

        $removals = $this->membershipRemovals(function () use ($id): void {
            $this->deliverEvent('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'accepted']);
            $this->deliverEvent('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'duplicate']);
            // The same change under a new id (InfoDot sent it again after a failure it only thought it had).
            $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();
        });

        $this->assertCount(1, $removals);
        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        $this->assertSame(1, DB::table('dotconnect_events')->where('event_id', $id)->count());
    }

    public function test_a_removal_event_infodot_does_not_bear_out_removes_nobody(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_removal_event_never_detaches_the_companys_owner_here(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([]);

        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertTrue($this->user->fresh()->ownsTeam($team->fresh()));
    }

    public function test_an_event_about_a_suspended_person_changes_nothing_and_ends_no_session(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');

        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_an_added_or_role_change_event_is_followed_at_once(): void
    {
        $team = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);

        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->deliverEvent('member.added', self::ACME, self::PERSON, ['role' => 'editor'])->assertOk();
        $this->assertSame('editor', $this->role($team));

        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')]);
        $this->deliverEvent('member.role_changed', self::ACME, self::PERSON, ['role' => 'admin'])->assertOk();
        $this->assertSame('admin', $this->role($team));
    }

    public function test_an_event_that_cannot_be_checked_with_infodot_is_refused_so_it_is_sent_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $jwt = $this->hub->pass(['aud' => 'ehail']);
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'company.updated', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::GLOBEX, 'occurred_at' => now()->toIso8601String()])
            ->assertOk(); // the signing key is now held

        $this->hub->down = true;
        $id = (string) Str::uuid();
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => $id, 'type' => 'member.removed', 'version' => 1, 'sequence' => 2, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertStatus(500);

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertDatabaseMissing('dotconnect_events', ['event_id' => $id]);
    }

    public function test_a_renamed_company_arrives_as_an_event(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->deliverEvent('company.updated', self::ACME, null, ['name' => 'Acme Holdings', 'changed' => ['name']])->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_an_event_about_a_company_or_person_unknown_here_or_a_closed_company_changes_nothing(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        [$ride] = $this->makeActiveRide('in_progress');
        $books = $this->books();

        $this->deliverEvent('member.removed', self::ACME, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb')->assertOk();
        $this->deliverEvent('company.updated', self::GLOBEX, null, ['name' => 'Globex'])->assertOk();
        $this->deliverEvent('company.closed', self::ACME, null)->assertOk();

        $this->assertSame('editor', $this->role($team));
        $this->assertSame(self::ACME, $team->fresh()->infodot_team_uuid);
        $this->assertSame(0, Team::where('infodot_team_uuid', self::GLOBEX)->count());
        $this->assertSame($books, $this->books());
        $this->assertSame('in_progress', $ride->fresh()->status);
    }

    public function test_only_infodot_may_deliver_events(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'ehail', 'azp' => 'files']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'member.removed', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertForbidden();
        $this->flushHeaders()->postJson('/api/connect/v1/events', [])->assertUnauthorized();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }
}
