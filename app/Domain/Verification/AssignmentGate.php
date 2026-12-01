<?php

namespace App\Domain\Verification;

use App\Domain\Verification\Events\DriverForcedOffline;
use App\Models\AuditLog;
use App\Models\DriverProfile;
use App\Models\User;
use App\Models\Vehicle;

/**
 * The go-online gate, applied again at the moment a driver takes a ride (EA-1, finding X-01).
 *
 * Going online checks the driver's profile, vehicle and documents once. A document can expire, be
 * rejected or the vehicle be taken out of service while the driver stays online, and the daily expiry
 * sweep is the only other thing that takes them offline. So every assignment (open-board claim, offer
 * accept, operator assignment) and every dispatch candidate list asks the same DriverEligibility again.
 *
 * A driver who fails is taken offline here (profile and dispatch availability, audited) so they stop
 * seeing offers, and the caller refuses the ride.
 */
class AssignmentGate
{
    public function __construct(private readonly DriverEligibility $eligibility) {}

    /**
     * Null when the driver may take rides in this vehicle; otherwise the refusal.
     */
    public function refusal(User $driver, ?Vehicle $vehicle): ?EligibilityResult
    {
        $vehicle ??= DriverProfile::withoutGlobalScope('user')->where('user_id', $driver->id)->first()?->activeVehicle();

        if ($vehicle === null) {
            return new EligibilityResult([[
                'code' => 'no_active_vehicle', 'subject' => 'vehicle', 'type' => null,
                'message' => 'Add a vehicle and make it active before taking rides.',
            ]]);
        }

        $result = $this->eligibility->canGoOnline($driver, $vehicle);

        return $result->allowed() ? null : $result;
    }

    /**
     * Take an ineligible driver offline. Call outside any transaction the caller is about to roll back.
     *
     * @param  list<string>  $codes
     */
    public function takeOffline(User $driver, array $codes, string $where): void
    {
        $profile = DriverProfile::withoutGlobalScope('user')->where('user_id', $driver->id)->first();

        if ($profile !== null && $profile->is_online) {
            DriverProfile::withoutGlobalScope('user')->whereKey($profile->id)->update(['is_online' => false]);
            AuditLog::record('driver.forced_offline', null, $profile, ['reason' => 'assignment_check', 'where' => $where, 'codes' => $codes]);
        }

        // Dispatch availability follows (TakeDriverOffline listener): withdraws a pending offer, keeps an on-trip driver on the trip.
        DriverForcedOffline::dispatch($driver->id, $codes);
    }

    public static function message(EligibilityResult $result): string
    {
        $first = $result->reasons[0]['message'] ?? null;

        return 'You cannot take rides right now'.($first ? ': '.$first : '.').' You have been taken offline.';
    }
}
