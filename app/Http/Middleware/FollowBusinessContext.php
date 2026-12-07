<?php

namespace App\Http\Middleware;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Enums\RideStatus;
use App\Models\DriverProfile;
use App\Models\Ride;
use App\Models\User;
use Closure;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Support\Connect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * R-81: while a person works in the fleet or business back office, their companies and roles follow InfoDot within
 * about a minute, instead of only at sign-in.
 *
 * Does nothing unless DOTCONNECT_ENABLED is on, the route is one of the back office's (DESK), the request has the
 * browser session, carries no bearer token, someone is signed in with that session, their account is linked to
 * InfoDot, and they are not on duty (see below).
 *
 * Dot.Ehail moves people first. Its company check (EnsureCompanyEntitled) is on the whole signed-in area and carries
 * its own safety exemptions; this follow is about the company side only and must never sit on a rider's or a
 * driver's path, so it is in no middleware group, it is not global, and it is NOT a Livewire persistent middleware
 * (the notification bell is on every page, trip screens included). It is route middleware on the DESK routes only
 * (routes/ehail/fleet.php, routes/ehail/business.php), and bootstrap/app.php orders it just ahead of the company
 * check there. Booking and requesting a ride, a ride's pages, the driver's trip stages, offers, poll and heartbeat,
 * going online or offline, location pings and live tracking, SOS and the whole safety flow, paying, cash received,
 * the card return, Paystack's webhook, trip-share links, the wallet and earnings, the dashboard, Jetstream's pages,
 * the operator console, broadcasting, sign-in and the health checks never reach it: nobody is looked up, nothing is
 * read from the cache, InfoDot is not asked and nothing is written, whoever is signed in. The scheduled commands are
 * not HTTP requests and never pass through any middleware. DESK says the same thing a second time in code, so a
 * rider's, a driver's, a safety or a payment route that is one day given this middleware still does not follow.
 *
 * Inside the two back offices these are deliberately NOT on the desk: registering a fleet and deciding a driver's
 * application (driver vetting), every vehicle action (who may drive what, and taking a vehicle off the road at once),
 * fleet trips and earnings, the business portal's landing page, applying, switching account and invitations (people
 * who are travellers or not yet members), approvals (a rider's trip waits on them), the booking page and its JSON,
 * business trips, invoices, statements and billing.
 *
 * On duty. A person with a ride that is requested, being searched for or held by a driver (as passenger or as
 * driver), or a driver who is online, is left completely alone even on the desk: no cache read, no question to
 * InfoDot, no change and no sign-out, until the trip ends and they are offline. So a driver suspended at InfoDot who
 * is on a live trip keeps their session everywhere, and an online driver is never signed out from under an offer.
 * The check is two indexed reads of this app's own database, made before anything else.
 *
 * No route is passed through as a constant machine path: the desk has no poll, heartbeat, ping or picture of its
 * own (those all live on routes that never reach this).
 *
 * When InfoDot cannot be reached the request carries on with what is already known here: Dot.Ehail is not one of
 * the platforms that close when the answer is unknown (R-81 decision 4 names Finance, HR and Files). The failure is
 * logged once and InfoDot is not asked again for that person for a minute, so an outage costs one slow request a
 * minute and not every one. A person InfoDot has suspended (and who is not on duty) is signed out before the route
 * runs, so nothing is left half done: no ride, vehicle, driver record, earning, payout or payment is changed by it.
 */
class FollowBusinessContext
{
    /** The fleet and business back office: the only routes this ever acts on. */
    public const DESK = [
        'fleet.home', 'fleet.alerts', 'fleet.drivers', 'fleet.drivers.show', 'fleet.vehicles', 'fleet.vehicles.create',
        'fleet.vehicles.show', 'fleet.maintenance', 'fleet.documents', 'fleet.settings', 'fleet.settings.update',
        'fleet.settings.managers.*',
        'business.people', 'business.people.*', 'business.departments.*', 'business.policies', 'business.policies.*',
        'business.settings', 'business.settings.update',
    ];

    /** How long InfoDot is left alone for a person after it could not be reached. */
    public const UNREACHABLE_SECONDS = 60;

    public function __construct(private FollowInfoDotContext $follow) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! Connect::enabled() || ! $request->routeIs(...self::DESK) || ! $request->hasSession() || filled($request->bearerToken())) {
            return $next($request);
        }

        // The browser session's person, as EnsureCompanyEntitled reads them.
        $user = Auth::guard('web')->user();

        if (! $user instanceof User || blank($user->infodot_user_uuid) || self::onDuty($user)) {
            return $next($request);
        }

        $unreachable = self::unreachableKey($user);

        if (Cache::has($unreachable)) {
            return $next($request);
        }

        try {
            $outcome = ($this->follow)($user);
        } catch (ConnectUnavailable $e) {
            Cache::put($unreachable, true, self::UNREACHABLE_SECONDS);
            Log::warning('Dot Connect: the business context could not be read; carrying on with what is known here.', ['reason' => $e->reason]);

            return $next($request);
        }

        if ($outcome === FollowInfoDotContext::ENDED) {
            return $this->signOut($request);
        }

        if ($outcome === FollowInfoDotContext::APPLIED) {
            // The person may have just lost the company they were working in. The sync has cleared it as their
            // current team, and their own workspace opens the next time the current team is read.
            $user->unsetRelation('currentTeam');
        }

        return $next($request);
    }

    /** Where "InfoDot could not be reached just now" is kept for a person. */
    public static function unreachableKey(User $user): string
    {
        return 'dotconnect:unreachable:'.$user->getKey();
    }

    /**
     * A trip in progress (the same states EnsureCompanyEntitled never interrupts: requested, searching or held by a
     * driver, as passenger or as driver), or a driver who is online and may be offered a ride at any moment.
     */
    public static function onDuty(User $user): bool
    {
        $passenger = RideStatus::values(array_values(array_filter(RideStatus::cases(), fn (RideStatus $status) => $status->isActiveForPassenger())));
        $driver = RideStatus::values(RideStatus::driverHoldingStates());

        return Ride::query()->where(fn ($q) => $q
            ->where(fn ($p) => $p->where('passenger_id', $user->id)->whereIn('status', $passenger))
            ->orWhere(fn ($d) => $d->where('driver_id', $user->id)->whereIn('status', $driver)))->exists()
            || DriverProfile::withoutGlobalScope('user')->where('user_id', $user->id)->where('is_online', true)->exists();
    }

    private function signOut(Request $request): Response
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return redirect()->route('login');
    }
}
