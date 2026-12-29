<?php

/*
 * Six people act at the same moment. Everybody gets an answer in plain words, nothing happens twice and nothing is lost.
 * The test suite cannot show this: it has one connection. It commits rows: never for a real database.
 */

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Domain\Business\BusinessAccounts;
use App\Domain\Business\BusinessRefusal;
use App\Domain\Business\Collections;
use App\Domain\Business\Models\BusinessAccount;
use App\Domain\Business\Models\BusinessMember;
use App\Domain\Business\Models\BusinessStatement;
use App\Domain\Comms\Models\SmsNumber;
use App\Domain\Comms\SmsNumbers;
use App\Domain\Earnings\Payouts\PayoutAccounts;
use App\Domain\Earnings\Payouts\PayoutService;
use App\Domain\Ops\Access\RoleAdministration;
use App\Domain\Ops\Drivers\DriverSuspension;
use App\Domain\Ops\Drivers\SuspensionService;
use App\Domain\Passenger\Models\SavedPlace;
use App\Domain\Payments\Models\Payment;
use App\Domain\Payments\Models\PaymentMethod;
use App\Domain\Payments\Models\Refund;
use App\Domain\Payments\PaymentMethods;
use App\Domain\Payments\Receipts\ReceiptIssuer;
use App\Domain\Payments\Refunds;
use App\Domain\Pricing\Admin\PricingAdmin;
use App\Domain\Pricing\Exceptions\ImmutablePricingRecord;
use App\Domain\Pricing\Models\PricingRuleSet;
use App\Domain\Safety\Models\TripShare;
use App\Domain\Safety\Models\TrustedContact;
use App\Domain\Safety\Models\UserReport;
use App\Domain\Safety\SafetyActionRefused;
use App\Domain\Safety\TripShareService;
use App\Domain\Safety\TrustedContactService;
use App\Domain\Safety\UserReportService;
use App\Http\Controllers\Ehail\DriverApplicationController;
use App\Http\Controllers\Passenger\SavedPlaceController;
use App\Models\Ride;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Request as Outgoing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Tests\Concerns\BusinessFixtures;
use Tests\Concerns\MoneyFixtures;
use Tests\Concerns\PricingFixtures;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Kernel::class)->bootstrap();
restore_exception_handler(); // so that a fault ends the script with an error, not with success
app()->isProduction() && exit('never in production');

config(['mail.default' => 'array', 'queue.default' => 'sync', 'money.commission.percent' => 20, 'money.cash.enabled' => true, 'money.payouts.minimum_minor' => 1000]);
Notification::fake(); // what the work tells people is not part of the moment

$make = new class(app())
{
    use BusinessFixtures, MoneyFixtures, PricingFixtures;

    public function __construct(protected $app)
    {
        $this->refundSeq = random_int(10_000, 2_000_000_000); // Paystack never gives two refunds one number
    }

    public function __call(string $method, array $with): mixed
    {
        return $this->{$method}(...$with);
    }
};
$make->enablePaystack();

if (isset($argv[1])) {
    $n = (int) $argv[2];
    $id = json_decode($argv[4], true);
    Http::fake(function (Outgoing $request) use ($id) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if ($request->method() === 'POST' && (str_ends_with($path, '/refund') || str_ends_with($path, '/charge_authorization'))) {
            file_put_contents($id['sent'], "money\n", FILE_APPEND | LOCK_EX);
            usleep(150_000); // Paystack takes its time, as it does
        }

        return null; // the answer comes from the stand-in below
    });
    $make->fakeMoneyPaystack();
    // Everything a page has read before the button is pressed is read before the moment, as it would be.
    $me = isset($id['people']) ? User::findOrFail($id['people'][$n]) : null;
    $me && Auth::setUser($me);
    $of = fn (string $model) => $model::query()->findOrFail($id['one']);
    $form = function (string $controller, array $fields) use ($me): Closure {
        $request = Request::create('/', 'POST', $fields);
        $request->setUserResolver(fn () => $me);
        $request->setLaravelSession(app('session.store'));
        app()->instance('request', $request);

        return function () use ($controller, $request) {
            $answer = app($controller)->store($request);
            session()->has('errors') && throw new HttpException(422, session('errors')->first());
            $answer->getStatusCode() >= 400 && throw new HttpException($answer->getStatusCode());
        };
    };
    $ready = match ($argv[1]) {
        'person' => fn () => app(ProvisionUserFromInfoDot::class)->create($id['email'], 'New Person', $id['uuid']),
        'company' => fn () => app(SyncTeamsFromInfoDot::class)($me, ['teams' => [['uuid' => $id['uuid'], 'name' => 'New company', 'role' => 'admin']], 'current_team_uuid' => $id['uuid']]),
        'apply' => fn () => app(BusinessAccounts::class)->apply($me, $id['form']),
        'decide' => (fn (BusinessAccount $a) => fn () => $n % 2 ? app(BusinessAccounts::class)->approve($a, $me, 100_000, 30, 7, null) : app(BusinessAccounts::class)->decline($a, $me, 'Not now'))($of(BusinessAccount::class)),
        'invite' => (fn (BusinessMember $m) => fn () => app(BusinessAccounts::class)->invite($m, ['email' => $id['email'], 'role' => BusinessMember::TRAVELLER]))($of(BusinessMember::class)->load('account')),
        'accept' => (fn (BusinessMember $m) => fn () => app(BusinessAccounts::class)->accept($m, $me))($of(BusinessMember::class)),
        'admins' => (fn (BusinessMember $a, BusinessMember $b) => fn () => $n % 2 ? app(BusinessAccounts::class)->remove($a, $b) : app(BusinessAccounts::class)->remove($b, $a))(BusinessMember::findOrFail($id['a']), BusinessMember::findOrFail($id['b'])),
        'operators' => (fn (User $other) => fn () => app(RoleAdministration::class)->removeOperator($me, $other))(User::findOrFail($id['people'][$n % 2 ? 0 : 1])),
        'suspend' => (fn (User $driver) => fn () => app(SuspensionService::class)->suspend($me, $driver, $id['why'], 'Seen by all'))($of(User::class)),
        'appeal' => (fn (DriverSuspension $s) => fn () => app(SuspensionService::class)->decideAppeal($me, $s, $n % 2 ? 'upheld' : 'rejected', 'As seen'))($of(DriverSuspension::class)),
        'bank' => fn () => app(PayoutAccounts::class)->add($me, ['payee_type' => 'driver', 'fleet_id' => null, 'account_holder' => $me->name, 'account_number' => '6200001111'.$n, 'bank_code' => '250655', 'bank_name' => 'Example Bank', 'account_type' => 'personal']),
        'batch' => fn () => app(PayoutService::class)->draftBatch(CarbonImmutable::parse($id['until']), $me),
        'refund' => (fn (Refund $r) => fn () => app(Refunds::class)->submit($r))($of(Refund::class)),
        'collect' => (fn (BusinessStatement $s) => fn () => app(Collections::class)->collectByCard($s))($of(BusinessStatement::class)),
        'receipt' => (fn (Payment $p) => fn () => app(ReceiptIssuer::class)->issueFor($p->ride, $p))(Payment::with('ride')->findOrFail($id['payments'][$n])),
        'share' => (fn (Ride $r) => fn () => app(TripShareService::class)->create($r, $me))($of(Ride::class)),
        'report' => (fn (UserReport $r) => fn () => app(UserReportService::class)->review($r, $me, $n % 2 ? 'actioned' : 'dismissed', 'As seen'))($of(UserReport::class)),
        'resend' => (fn (TrustedContact $c) => fn () => app(TrustedContactService::class)->resend($c))($of(TrustedContact::class)),
        'tariff' => (fn (PricingRuleSet $r) => fn () => app(PricingAdmin::class)->publishRuleSet($r, $me))(PricingRuleSet::findOrFail($id['drafts'][$n % 2])),
        'code' => fn () => app(SmsNumbers::class)->confirm($me, '00000'.$n),
        'card' => (fn (PaymentMethod $m) => fn () => app(PaymentMethods::class)->setDefault($m))(PaymentMethod::findOrFail($id['cards'][$n])),
        'home' => $form(SavedPlaceController::class, ['kind' => 'home', 'address' => "{$n} Long Street", 'lat' => -33.9, 'lng' => 18.4]),
        'drive' => $form(DriverApplicationController::class, $id['form']),
    };
    DB::connection()->getPdo();
    while (microtime(true) < (float) $argv[3]) {
        usleep(200);
    }
    try {
        $ready();
        echo 'fine';
    } catch (ValidationException|HttpException|BusinessRefusal|SafetyActionRefused|ImmutablePricingRecord|InvalidArgumentException $e) {
        getenv('WHY') && fwrite(STDERR, $argv[1].': '.$e->getMessage()."\n");
        echo 'refused';
    }
    exit(0);
}

/** @return array<string, int> what the six said */
function six(string $what, array $ids): array
{
    $start = sprintf('%.4F', microtime(true) + 1.3);
    // The cache is a real one, shared by all six: it is where two of them find out that the other is already sending the money.
    $all = array_map(fn (int $n): Process => new Process([PHP_BINARY, __FILE__, $what, (string) $n, $start, json_encode($ids)],
        env: ['APP_ENV' => 'testing', 'CACHE_STORE' => 'file', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'BROADCAST_CONNECTION' => 'null'], timeout: 60), range(0, 5));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());
    getenv('WHY') && fwrite(STDERR, $all[1]->getErrorOutput());
    $said = array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() && in_array($p->getOutput(), ['fine', 'refused'], true) ? $p->getOutput() : 'ERROR '.trim(preg_replace('/\s+/', ' ', mb_substr($p->getErrorOutput().$p->getOutput(), 0, 300))), $all));
    ksort($said);

    return $said;
}

$bad = 0;
/** @param int|null $fine how many should have been told yes; null when either answer is right */
$say = function (string $what, int $round, bool $ok, array $said, string $found, ?int $fine) use (&$bad): void {
    $ok = $ok && array_diff_key($said, ['fine' => 1, 'refused' => 1]) === [] && ($fine === null || ($said['fine'] ?? 0) === $fine);
    $bad += $ok ? 0 : 1;
    echo $ok ? 'ok   ' : 'FAIL ', "round {$round}, {$what}: {$found}; ", json_encode($said), "\n";
};
$make->fakeMoneyPaystack();
$make->setUpBusiness();
$person = fn (string $name): User => User::factory()->withPersonalTeam()->create(['name' => $name]);
$one = fn (User $u): array => ['people' => array_fill(0, 6, $u->id)];
$count = fn (string $table, array $where): int => DB::table($table)->where($where)->count();
$sent = tempnam(sys_get_temp_dir(), 'ehail');

for ($round = 1; $round <= (int) (getenv('ROUNDS') ?: 3); $round++) {
    $people = array_map(fn (int $n) => $person("Person {$n}"), range(0, 5));
    $here = ['people' => array_map(fn (User $u) => $u->id, $people)];
    $operator = $make->makeOperator();

    $said = six('person', ['uuid' => (string) Str::uuid(), 'email' => $email = 'race-'.Str::uuid().'@example.test']);
    $found = $count('users', ['email' => $email]);
    $say('one new person signs in on six screens', $round, $found === 1, $said, "{$found} account", 6);

    $said = six('company', $here + ['uuid' => $new = (string) Str::uuid()]);
    $made = DB::table('teams')->where('infodot_team_uuid', $new)->get();
    $found = $made->count() === 1 ? 1 + $count('team_user', ['team_id' => $made[0]->id]) : 0;
    $say('six people of a new company sign in', $round, $found === 6, $said, $made->count()." company, {$found} people", 6);

    $company = Team::forceCreate(['user_id' => $people[0]->id, 'name' => 'Race company', 'personal_team' => false]);
    array_map(fn (User $u) => $company->users()->attach($u->id, ['role' => 'admin']), array_slice($people, 1));
    $form = ['team_id' => $company->id, 'legal_name' => 'Race Logistics', 'registration_number' => '2019/123456/07', 'billing_email' => 'accounts@race.example', 'address_line1' => '1 Long Street', 'city' => 'Cape Town', 'country' => 'ZA', 'billing_mode' => 'invoice'];
    $said = six('apply', $here + ['form' => $form]);
    $found = $count('business_accounts', ['team_id' => $company->id]);
    $say('six colleagues apply for a business account', $round, $found === 1, $said, "{$found} account", 1);

    $account = BusinessAccount::where('team_id', $company->id)->orderBy('id')->firstOrFail();
    $said = six('decide', $one($operator) + ['one' => $account->id]);
    // A declined application may still be approved afterwards; an approved one is never declined.
    $say('one application approved and declined', $round, in_array($account->refresh()->status, ['active', 'declined'], true) && ($said['fine'] ?? 0) <= 2 && ($account->status === 'active' || ($said['fine'] ?? 0) === 1), $said, "it is {$account->status}", null);

    [$account, $admin] = $make->businessAccount();
    $said = six('invite', $one($admin->user) + ['one' => $admin->id, 'email' => $people[0]->email]);
    $found = $count('business_members', ['business_account_id' => $account->id, 'email' => strtolower($people[0]->email)]);
    $say('one person invited six times', $round, $found === 1, $said, "{$found} invitation", 1);

    $invited = BusinessMember::where('business_account_id', $account->id)->where('email', strtolower($people[0]->email))->firstOrFail();
    $said = six('accept', $one($people[0]) + ['one' => $invited->id]);
    $found = $count('payment_methods', ['user_id' => $people[0]->id, 'business_account_id' => $account->id]);
    $say('one invitation accepted in six windows', $round, $found === 1, $said, "{$found} way to pay", 1);

    $second = $make->member($account, BusinessMember::ADMIN);
    $said = six('admins', ['a' => $admin->id, 'b' => $second->id]);
    $found = $count('business_members', ['business_account_id' => $account->id, 'role' => BusinessMember::ADMIN, 'status' => BusinessMember::ACTIVE]);
    $say('two account admins remove each other', $round, $found === 1, $said, "{$found} left", null); // taking someone off twice is no fault

    $driver = $make->makeApprovedDriver();
    $said = six('suspend', $one($operator) + ['one' => $driver->id, 'why' => array_key_first(SuspensionService::REASONS)]);
    $found = $count('driver_suspensions', ['user_id' => $driver->id]);
    $say('one driver suspended by six', $round, $found === 1, $said, "{$found} suspension", 1);

    $suspension = DriverSuspension::where('user_id', $driver->id)->orderBy('id')->firstOrFail();
    $suspension->forceFill(['appeal_status' => 'open', 'appeal_text' => 'Please look again', 'appealed_at' => now()])->save();
    $said = six('appeal', $one($make->makeOperator()) + ['one' => $suspension->id]);
    $suspension->refresh();
    $say('one appeal upheld and rejected', $round, ($suspension->appeal_status === 'upheld') === ($suspension->lifted_at !== null), $said, "it is {$suspension->appeal_status}", 1);

    $said = six('bank', $one($people[1]));
    $found = $count('payout_accounts', ['user_id' => $people[1]->id, 'is_active' => true]);
    $free = DB::table('payout_accounts')->where('user_id', $people[1]->id)->whereNull('payable_from')->count();
    $say('six bank accounts added at once', $round, $found === 1 && $free === 1, $said, "{$found} in use, {$free} without a waiting time", 6);

    $driver = $make->makeApprovedDriver();
    $make->savedCard($people[2]);
    $payments = array_map(fn () => Payment::where('ride_id', $make->completeTrip($people[2], $driver, '90.00')->id)->firstOrFail(), range(0, 5));
    $said = six('batch', $one($operator) + ['until' => $until = now()->subDays(900)->addDays(DB::table('payout_batches')->count())->toDateString()]);
    $found = DB::table('payout_batches')->whereDate('period_end', $until)->count();
    $say('the payments of a week drawn up six times', $round, $found === 1, $said, "{$found} batch", 6);

    $refund = Refund::create(['payment_id' => $payments[0]->id, 'ride_id' => $payments[0]->ride_id, 'amount_minor' => 500, 'currency' => 'ZAR', 'reason' => 'goodwill', 'method' => 'paystack',
        'status' => Refund::REQUESTED, 'idempotency_key' => (string) Str::uuid(), 'requested_by' => $operator->id]);
    file_put_contents($sent, '');
    $said = six('refund', ['one' => $refund->id, 'sent' => $sent]);
    $found = count(file($sent));
    $say('one refund sent by six', $round, $found === 1, $said, "sent {$found} times", 6);

    DB::table('receipts')->whereIn('ride_id', array_map(fn (Payment $p) => $p->ride_id, $payments))->delete();
    $said = six('receipt', ['payments' => array_map(fn (Payment $p) => $p->id, $payments)]);
    $found = DB::table('receipts')->whereIn('ride_id', array_map(fn (Payment $p) => $p->ride_id, $payments))->distinct()->count('number');
    $say('six receipts', $round, $found === 6, $said, "{$found} numbers", 6);

    [$account, $admin] = $make->businessAccount();
    $account->forceFill(['billing_mode' => BusinessAccount::CARD, 'card_payment_method_id' => $make->savedCard($admin->user)->id])->save();
    $statement = BusinessStatement::create(['business_account_id' => $account->id, 'number' => 'RACE-'.$account->id, 'period' => '2026-01', 'period_start' => now()->subMonths(2), 'period_end' => now()->subMonth(),
        'opening_minor' => 0, 'charges_minor' => 5000, 'payments_minor' => 0, 'closing_minor' => 5000, 'tax_minor' => 0, 'currency' => 'ZAR', 'billing_mode' => BusinessAccount::CARD, 'status' => BusinessStatement::ISSUED,
        'issued_at' => now(), 'due_at' => now(), 'snapshot' => []]);
    file_put_contents($sent, '');
    $said = six('collect', ['one' => $statement->id, 'sent' => $sent]);
    $found = count(file($sent));
    $say('one company card charged by six runs', $round, $found === 1, $said, "charged {$found} times", 6);

    $ride = $make->makeRide([], $people[3]);
    for ($n = 0; $n < 8; $n++) {
        TripShare::create(['ride_id' => $ride->id, 'created_by' => $people[3]->id, 'token_hash' => hash('sha256', Str::random(40)), 'expires_at' => now()->addHour()]);
    }
    $said = six('share', $one($people[3]) + ['one' => $ride->id]);
    $found = $count('trip_shares', ['ride_id' => $ride->id]);
    $say('two share links left, asked for by six', $round, $found === 10, $said, "{$found} links", 2);

    $report = UserReport::create(['reporter_id' => $people[0]->id, 'reported_user_id' => $driver->id, 'reporter_role' => 'passenger', 'category' => 'other', 'status' => 'open', 'dedupe_key' => 'race:'.Str::uuid()]);
    $said = six('report', $one($operator) + ['one' => $report->id]);
    $say('one report acted on and dismissed', $round, true, $said, 'it is '.$report->refresh()->status, 1);

    $contact = TrustedContact::create(['user_id' => $people[0]->id, 'name' => 'Race contact', 'email' => 'contact@race.example', 'email_hash' => hash('sha256', 'contact@race.example')]);
    $said = six('resend', ['one' => $contact->id]);
    $say('one confirmation email asked for six times', $round, true, $said, ($said['fine'] ?? 0).' sent', 1);

    $live = $make->publishedRuleSet(['name' => 'Race tariff']);
    $drafts = [app(PricingAdmin::class)->newRuleSetVersion($live, $operator)->id, app(PricingAdmin::class)->newRuleSetVersion($live, $operator)->id];
    $said = six('tariff', $one($operator) + ['drafts' => $drafts]);
    $found = DB::table('pricing_rule_sets')->where('lineage_key', $live->lineage_key)->where('status', 'published')->whereNull('retired_at')->count();
    $say('two new versions of one tariff published', $round, $found === 1, $said, "{$found} in force", 2);
    DB::table('pricing_rule_sets')->where('lineage_key', $live->lineage_key)->update(['status' => 'retired', 'retired_at' => now()]);

    SmsNumber::create(['user_id' => $people[4]->id, 'number' => '+27821234567', 'code_hash' => str_repeat('0', 64), 'code_expires_at' => now()->addMinutes(5), 'code_attempts' => 4, 'code_sent_at' => now()->subMinutes(2)]);
    $said = six('code', $one($people[4]));
    $found = (int) SmsNumber::where('user_id', $people[4]->id)->value('code_attempts');
    $say('one guess left, six guesses', $round, $found === 5, $said, "{$found} guesses taken of 5", 0);

    $cards = array_map(fn (int $n) => $make->savedCard($people[5], ['signature' => "SIG_race_{$n}", 'is_default' => $n === 0])->id, range(0, 5));
    $said = six('card', ['cards' => $cards]);
    $found = $count('payment_methods', ['user_id' => $people[5]->id, 'is_default' => true]);
    $say('six cards made the usual one', $round, $found === 1, $said, "{$found} usual card", 6);

    $said = six('home', $one($people[5]));
    $found = SavedPlace::where(['user_id' => $people[5]->id, 'kind' => 'home'])->count();
    $say('one home address saved six times', $round, $found === 1, $said, "{$found} home", 6);

    $form = ['license_number' => 'LIC'.Str::random(8), 'id_number' => 'ID'.Str::random(8), 'new_fleet_name' => $fleet = 'Fleet '.Str::random(8), 'vehicle_make' => 'Toyota', 'vehicle_model' => 'Corolla', 'vehicle_year' => 2022, 'vehicle_color' => 'White', 'vehicle_plate_number' => 'CA '.Str::random(6), 'vehicle_type' => 'standard'];
    $said = six('drive', $one($people[4]) + ['form' => $form]);
    [$fleets, $found] = [$count('fleets', ['name' => $fleet]), $count('driver_profiles', ['user_id' => $people[4]->id])];
    $say('one driver application sent six times', $round, $fleets === 1 && $found === 1, $said, "{$found} application, {$fleets} fleet", 1);

    // Last, because it leaves nobody else in charge.
    $other = $make->makeOperator();
    DB::table('users')->whereNotIn('id', [$operator->id, $other->id])->update(['is_platform_operator' => false]);
    $said = six('operators', ['people' => [$operator->id, $other->id, $operator->id, $other->id, $operator->id, $other->id]]);
    $found = $count('users', ['is_platform_operator' => true]);
    $say('two administrators remove each other', $round, $found === 1, $said, "{$found} left", null);
}

$sums = DB::table('ledger_entries')->selectRaw('coalesce(sum(debit_minor), 0) as d, coalesce(sum(credit_minor), 0) as c')->first();
$bad += (int) $sums->d === (int) $sums->c ? 0 : 1;
echo (int) $sums->d === (int) $sums->c ? "ok   the ledger balances: {$sums->d} on each side\n" : "FAIL the ledger does not balance\n";
echo $bad === 0 ? "EVERY RACE CAME OUT RIGHT\n" : "{$bad} RACES WENT WRONG\n";
exit($bad === 0 ? 0 : 1);
