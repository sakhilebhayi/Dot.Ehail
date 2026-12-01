<?php

namespace App\Http\Controllers\Ehail;

use App\Http\Controllers\Controller;
use App\Models\Ride;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * One link for a ride in every notice and email: it opens the Route Line page for whoever follows it (EA-5, U-02).
 *
 * Notices used to link /rides/{id}, the pre-R-46 page with its own hard-coded colours and no theme. The passenger
 * lands on their trip page, the assigned driver on theirs, an operator on the ops ride page; anyone else the ride
 * policy lets in (a fleet owner) keeps the older page.
 */
class RideOpenController extends Controller
{
    public function __invoke(Request $request, Ride $ride): RedirectResponse
    {
        Gate::authorize('view', $ride);
        $user = $request->user();

        return redirect()->route(match (true) {
            $user->id === $ride->passenger_id => 'ride.trip',
            $user->id === $ride->driver_id => 'drive.trips.show',
            $user->isPlatformOperator() => 'ops.rides.show',
            default => 'rides.show',
        }, $ride);
    }
}
