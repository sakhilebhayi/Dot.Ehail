<?php

namespace App\Http\Controllers\Ehail;

use App\Domain\Safety\Seams\RidePinSource;
use App\Http\Controllers\Controller;
use App\Models\DriverProfile;
use App\Models\Ride;
use App\Models\RidePayment;
use App\Models\RideRating;
use App\Services\Payments\Paystack\PaystackConfig;
use App\Support\Like;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class RideController extends Controller
{
    /**
     * Searchable ride list, limited to the rides the user may see (their
     * own, their fleet's, or everything for a platform operator) -- the
     * search only ever runs inside that set.
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Ride::class);

        $search = trim((string) $request->get('q', ''));

        $rides = Ride::visibleTo($request->user())
            ->with(['driver', 'passenger', 'vehicle'])
            ->when($search !== '', function ($query) use ($search, $request) {
                $query->where(function ($q) use ($search, $request) {
                    $q->whereRaw("lower(pickup_address) like ? escape '!'", [Like::contains($search)])
                        ->orWhereRaw("lower(dropoff_address) like ? escape '!'", [Like::contains($search)])
                        ->orWhereHas('driver', fn ($d) => $d->whereRaw("lower(name) like ? escape '!'", [Like::contains($search)]))
                        // Searching riders by name is for operators; a driver sees riders' first names only (S-08).
                        ->when($request->user()->isPlatformOperator(), fn ($q) => $q->orWhereHas('passenger', fn ($p) => $p->whereRaw("lower(name) like ? escape '!'", [Like::contains($search)])));
                });
            })
            ->latest()
            ->paginate(15)
            ->withQueryString();

        return view('rides.index', [
            'rides' => $rides,
            'search' => $search,
        ]);
    }

    /**
     * Show a single ride. Authorization is delegated to RidePolicy.
     */
    public function show(Ride $ride, PaystackConfig $paystack): View
    {
        Gate::authorize('view', $ride);

        $ride->load(['driver', 'passenger', 'vehicle', 'ratings.rater']);

        // The driver's public standing: an aggregate only, never the
        // comments or who left them.
        $driverRating = $ride->driver_id
            ? [
                'average' => DriverProfile::withoutGlobalScope('user')->where('user_id', $ride->driver_id)->value('rating'),
                'count' => RideRating::where('rated_user_id', $ride->driver_id)->where('rated_role', RideRating::ROLE_DRIVER)->count(),
            ]
            : null;

        return view('rides.show', [
            'ride' => $ride,
            'driverRating' => $driverRating,
            'paidPayment' => $ride->payment_status === 'paid'
                ? RidePayment::where('ride_id', $ride->id)->where('status', RidePayment::STATUS_PAID)->latest('paid_at')->first()
                : null,
            'paymentsEnabled' => $paystack->canTakePayments(),
            // The trip PIN for the passenger only, from driver assignment until the trip starts (same rule as the feed).
            'tripPin' => request()->user()?->id === $ride->passenger_id ? app(RidePinSource::class)->forPassenger($ride)['pin'] : null,
            'testMode' => $paystack->isTestMode(),
        ]);
    }
}
