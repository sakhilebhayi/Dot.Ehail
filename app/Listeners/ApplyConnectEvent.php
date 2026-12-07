<?php

namespace App\Listeners;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Events\ConnectEventReceived;

/**
 * A change InfoDot has just told Dot.Ehail about (R-81).
 *
 * Anything about a person known here (added, removed, another role): the package has already dropped what it held for
 * them, so InfoDot is asked now and the answer is applied as it is in the back office (FollowInfoDotContext, and
 * through it the sign-in sync). The event is the prompt, never the authority: nobody gains or loses a company on an
 * event alone. If InfoDot cannot be asked this fails, and InfoDot sends the event again later. A person InfoDot has
 * suspended is not touched here and no session is ended by an event: the back office signs them out at their next
 * request there, and never while they have a trip in progress or are online as a driver. A company's new name is
 * taken as it is.
 *
 * This runs on InfoDot's own server-to-server call, not on anyone's request, so it slows nobody. It changes company
 * memberships only: no ride, fare, payment, earning, payout, vehicle, driver record, document, rating, safety record,
 * fleet manager or business account member is read or changed by any event, whether or not the person is on a trip.
 * A closed company changes nothing here by itself: each person leaves it as InfoDot stops listing them.
 *
 * Auto-discovered by Laravel from the handle() type-hint; do not also register it by hand or every event would be
 * applied twice.
 */
class ApplyConnectEvent
{
    public function __construct(private FollowInfoDotContext $follow) {}

    public function handle(ConnectEventReceived $event): void
    {
        if (str_starts_with($event->type, 'member.') && filled($event->personUuid)) {
            $user = User::where('infodot_user_uuid', $event->personUuid)->first();

            if ($user) {
                ($this->follow)($user);
            }

            return;
        }

        $name = $event->data['name'] ?? null;

        if ($event->type === ConnectEventReceived::COMPANY_UPDATED && filled($event->companyUuid) && is_string($name) && trim($name) !== '') {
            $team = Team::where('infodot_team_uuid', $event->companyUuid)->first();

            if ($team && $team->name !== $name) {
                $team->forceFill(['name' => mb_substr($name, 0, 255)])->save();
            }
        }
    }
}
