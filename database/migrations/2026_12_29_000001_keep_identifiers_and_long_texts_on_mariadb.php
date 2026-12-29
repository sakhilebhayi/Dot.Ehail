<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Only on MariaDB; SQLite and PostgreSQL already work this way, so nothing changes there.
 *
 *  - Addresses, codes, keys and references are compared letter for letter. MariaDB's own rule treats jose@ and josé@ as one address, and AB-1 and ab-1 as
 *    one code.
 *  - A long text may be longer than the 64 KB MariaDB gives a `text` column.
 *  - An incentive without an end is kept for fifty years, and MariaDB's `timestamp` stops in January 2038.
 *  - A driver has one active vehicle: the other databases have an index for the active ones only, MariaDB gets a hidden
 *    column that holds the driver while the vehicle is active.
 *  - A ledger entry is one positive debit or one positive credit, and a receipt is never changed.
 *
 * It can run more than once.
 */
return new class extends Migration
{
    private const LETTER_FOR_LETTER = [
        'users' => ['email', 'infodot_user_uuid'], 'password_reset_tokens' => ['email'], 'team_invitations' => ['email'], 'teams' => ['infodot_team_uuid'],
        'personal_access_tokens' => ['token'], 'dotsso_claims' => ['claim_id', 'user_key', 'email'], 'dotconnect_events' => ['event_id'],
        'cache' => ['key'], 'cache_locks' => ['key'], 'job_batches' => ['id'], 'sessions' => ['id'], 'idempotency_keys' => ['scope', 'key', 'request_hash'],
        'business_members' => ['email', 'invite_token_hash'], 'business_charges' => ['reference'], 'business_payments' => ['reference'],
        'business_statements' => ['number'], 'commission_plans' => ['lineage_key'], 'pricing_rule_sets' => ['lineage_key'], 'promotions' => ['code'],
        'driver_earnings' => ['source_key'], 'driver_profiles' => ['id_number_hash', 'license_number_hash'], 'vehicles' => ['plate_number'],
        'finance_issues' => ['dedupe_key'], 'ledger_journals' => ['idempotency_key'], 'ledger_entries' => ['account'], 'money_sequences' => ['name'],
        'receipts' => ['number'], 'refunds' => ['idempotency_key', 'provider_refund_id'], 'payouts' => ['reference', 'provider_transfer_code'],
        'payout_accounts' => ['account_number_index', 'bank_code', 'provider_recipient_code'], 'payment_methods' => ['signature'],
        'payment_webhook_events' => ['event_key', 'reference'], 'ride_payments' => ['idempotency_key', 'provider_transaction_id', 'reference'],
        'notification_deliveries' => ['event_key', 'collapse_key', 'provider_id'], 'push_subscriptions' => ['endpoint_hash'],
        'ride_categories' => ['key'], 'ride_events' => ['transition_key'], 'route_cache' => ['cache_key'], 'service_areas' => ['slug'], 'zones' => ['slug'],
        'safety_check_ins' => ['dedupe_key'], 'safety_incidents' => ['idempotency_key', 'reference'], 'security_known_devices' => ['device_hash'],
        'support_cases' => ['reference'], 'trip_shares' => ['token_hash'], 'trusted_contacts' => ['confirm_token_hash', 'email_hash'],
        'user_reports' => ['dedupe_key'],
    ];

    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $columns = DB::select('select table_name as t, column_name as c, column_type as type, is_nullable as empty_allowed, column_default as standard from information_schema.columns where table_schema = database() order by table_name, ordinal_position');

        foreach ($columns as $column) {
            if ($column->type === 'text') {
                $this->modify($column, 'mediumtext');
            } elseif ("{$column->t}.{$column->c}" === 'incentive_progress.window_end') {
                $this->modify($column, 'datetime');
            } elseif (in_array($column->c, self::LETTER_FOR_LETTER[$column->t] ?? [], true)) {
                $this->modify($column, $column->type.' character set utf8mb4 collate utf8mb4_bin');
            }
        }

        if (! Schema::hasIndex('vehicles', 'vehicles_one_active_per_driver')) {
            Schema::table('vehicles', function (Blueprint $table): void {
                $table->unsignedBigInteger('active_driver_profile_id')->virtualAs('if(is_active, driver_profile_id, null)')->invisible();
                $table->unique('active_driver_profile_id', 'vehicles_one_active_per_driver');
            });
        }

        DB::unprepared('drop trigger if exists receipts_no_update');
        DB::unprepared("create trigger receipts_no_update before update on receipts for each row signal sqlstate '45000' set message_text = 'receipts are immutable'");
        DB::statement('alter table ledger_entries drop constraint if exists ledger_entries_one_sided');
        DB::statement('alter table ledger_entries add constraint ledger_entries_one_sided check ((debit_minor > 0 and credit_minor = 0) or (credit_minor > 0 and debit_minor = 0))');
    }

    public function down(): void
    {
        // The columns hold what they held before. The rules go with their tables, but the older set-up expects to find the vehicles without the hidden column.
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && Schema::hasIndex('vehicles', 'vehicles_one_active_per_driver')) {
            DB::statement('alter table vehicles drop index vehicles_one_active_per_driver, drop column active_driver_profile_id');
        }
    }

    private function modify(object $column, string $type): void
    {
        $standard = $column->standard === null || $column->standard === 'NULL' ? '' : ' default '.$column->standard;

        DB::statement("alter table `{$column->t}` modify `{$column->c}` {$type} ".($column->empty_allowed === 'YES' ? 'null' : 'not null').$standard);
    }
};
