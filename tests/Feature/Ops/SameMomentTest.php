<?php

namespace Tests\Feature\Ops;

use App\Domain\Business\BusinessAccounts;
use App\Domain\Business\BusinessRefusal;
use App\Domain\Business\Models\BusinessAccount;
use App\Domain\Business\Models\BusinessMember;
use App\Domain\Earnings\Payouts\PayoutAccounts;
use App\Domain\Ops\Access\RoleAdministration;
use App\Domain\Ops\Drivers\DriverSuspension;
use App\Domain\Ops\Drivers\SuspensionService;
use App\Domain\Payments\Models\Payment;
use App\Domain\Payments\Models\Refund;
use App\Domain\Payments\Refunds;
use App\Domain\Pricing\Admin\PricingAdmin;
use App\Domain\Pricing\Exceptions\ImmutablePricingRecord;
use App\Domain\Pricing\Models\PricingRuleSet;
use App\Domain\Safety\Models\TrustedContact;
use App\Domain\Safety\Models\UserReport;
use App\Domain\Safety\SafetyActionRefused;
use App\Domain\Safety\TrustedContactService;
use App\Domain\Safety\UserReportService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BusinessFixtures;
use Tests\Concerns\MoneyFixtures;
use Tests\Concerns\PricingFixtures;
use Tests\TestCase;

/** Two people have the same page open and both press a button: the second one's page shows what was true a moment ago. tests/Fixtures/ehail-race.php does the same with six real processes. */
class SameMomentTest extends TestCase
{
    use BusinessFixtures, MoneyFixtures, PricingFixtures, RefreshDatabase;

    private function refused(callable $second): void
    {
        try {
            $second();
        } catch (ValidationException|BusinessRefusal|SafetyActionRefused|ImmutablePricingRecord) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('The second one was not told that it had already been done.');
    }

    public function test_a_refund_that_was_sent_is_not_sent_again_from_a_page_opened_before(): void
    {
        $this->enablePaystack();
        $this->fakeMoneyPaystack();
        $this->savedCard($passenger = $this->passenger());
        $payment = Payment::where('ride_id', $this->completeTrip($passenger)->id)->sole();
        $first = Refund::create(['payment_id' => $payment->id, 'ride_id' => $payment->ride_id, 'amount_minor' => 500, 'currency' => 'ZAR', 'reason' => 'goodwill', 'method' => 'paystack',
            'status' => Refund::REQUESTED, 'idempotency_key' => 'same-moment', 'requested_by' => $this->makeOperator()->id]);
        $second = Refund::findOrFail($first->id);

        app(Refunds::class)->submit($first);
        $this->assertSame(Refund::PENDING, app(Refunds::class)->submit($second)->status);

        $this->assertCount(1, $this->paystackRequests('/refund'));
    }

    public function test_an_application_gets_one_answer_and_an_invitation_is_used_once(): void
    {
        $this->setUpBusiness();
        [$account, $admin] = $this->businessAccount();
        $account->forceFill(['status' => BusinessAccount::PENDING])->save();
        $second = BusinessAccount::findOrFail($account->id);
        $operator = $this->makeOperator();
        app(BusinessAccounts::class)->approve($account, $operator, 5000, 30, 7, null);
        $this->refused(fn () => app(BusinessAccounts::class)->decline($second, $operator, 'No'));
        $this->assertSame(BusinessAccount::ACTIVE, $account->refresh()->status);

        $person = $this->passenger();
        $first = app(BusinessAccounts::class)->invite($admin->load('account'), ['email' => $person->email, 'role' => BusinessMember::TRAVELLER]);
        $again = BusinessMember::findOrFail($first->id);
        app(BusinessAccounts::class)->accept($first, $person);
        $this->refused(fn () => app(BusinessAccounts::class)->accept($again, $person));
        $this->assertSame(1, DB::table('payment_methods')->where('user_id', $person->id)->count());
    }

    public function test_admins_who_remove_each_other_leave_one(): void
    {
        $this->setUpBusiness();
        [$account, $first] = $this->businessAccount();
        $second = $this->member($account, BusinessMember::ADMIN);
        $firstSeen = BusinessMember::findOrFail($first->id);
        $secondSeen = BusinessMember::findOrFail($second->id);

        app(BusinessAccounts::class)->remove($first, $second);
        $this->refused(fn () => app(BusinessAccounts::class)->remove($secondSeen, $firstSeen));
        $this->assertSame(BusinessMember::ACTIVE, $first->refresh()->status);

        User::query()->update(['is_platform_operator' => false]);
        [$one, $two] = [$this->makeOperator(), $this->makeOperator()];
        [$oneSeen, $twoSeen] = [User::findOrFail($one->id), User::findOrFail($two->id)];
        app(RoleAdministration::class)->removeOperator($one, $two);
        $this->refused(fn () => app(RoleAdministration::class)->removeOperator($twoSeen, $oneSeen));
        $this->assertTrue((bool) $one->refresh()->is_platform_operator);
    }

    public function test_a_driver_is_suspended_once_and_an_appeal_gets_one_answer(): void
    {
        $operator = $this->makeOperator();
        $driver = $this->makeApprovedDriver();
        $first = app(SuspensionService::class)->suspend($operator, $driver, array_key_first(SuspensionService::REASONS), 'Seen');
        $this->refused(fn () => app(SuspensionService::class)->suspend($operator, $driver, array_key_first(SuspensionService::REASONS), 'Seen'));
        app(SuspensionService::class)->appeal($driver, $first, 'Please look again');
        $second = DriverSuspension::findOrFail($first->id);
        $judge = $this->makeOperator();

        app(SuspensionService::class)->decideAppeal($judge, $first, 'rejected', 'No');
        $this->refused(fn () => app(SuspensionService::class)->decideAppeal($judge, $second, 'upheld', 'Yes'));

        $this->assertNull($first->refresh()->lifted_at);
    }

    public function test_reports_reminders_and_tariffs_are_decided_on_what_is_saved_now(): void
    {
        $operator = $this->makeOperator();
        $person = $this->passenger();
        $report = UserReport::create(['reporter_id' => $person->id, 'reported_user_id' => $operator->id, 'reporter_role' => 'passenger', 'category' => 'other', 'status' => 'open', 'dedupe_key' => 'same']);
        $seen = UserReport::findOrFail($report->id);
        app(UserReportService::class)->review($report, $operator, 'actioned', 'Done');
        $this->refused(fn () => app(UserReportService::class)->review($seen, $operator, 'dismissed', 'Nothing'));

        $contact = TrustedContact::create(['user_id' => $person->id, 'name' => 'Sipho', 'email' => 'sipho@example.com', 'email_hash' => hash('sha256', 'sipho@example.com')]);
        $seen = TrustedContact::findOrFail($contact->id);
        app(TrustedContactService::class)->resend($contact);
        $this->refused(fn () => app(TrustedContactService::class)->resend($seen));

        $live = $this->publishedRuleSet();
        $draft = app(PricingAdmin::class)->newRuleSetVersion($live, $operator);
        $seen = PricingRuleSet::findOrFail($draft->id);
        app(PricingAdmin::class)->publishRuleSet($draft, $operator);
        $this->refused(fn () => app(PricingAdmin::class)->publishRuleSet($seen, $operator));
        $this->assertSame('published', $draft->refresh()->status);
        $this->assertNull($draft->retired_at);
    }

    /** The second one waits for the first; what shows it is that the person's row is asked for before their accounts are looked at. */
    public function test_a_person_is_held_while_their_bank_account_is_changed(): void
    {
        $driver = $this->makeApprovedDriver();
        DB::enableQueryLog();
        app(PayoutAccounts::class)->add($driver, ['payee_type' => 'driver', 'fleet_id' => null, 'account_holder' => 'T', 'account_number' => '62000011112', 'bank_code' => '250655', 'bank_name' => 'Example Bank', 'account_type' => 'personal']);

        $this->assertStringContainsString('users', DB::getQueryLog()[0]['query']);
    }
}
