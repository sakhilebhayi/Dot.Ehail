<?php

namespace App\Notifications;

use App\Models\DriverProfile;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Route;

/**
 * In-app (database channel only) notification for a new driver application
 * (a `DriverProfile` created with `status = pending`). Fired automatically
 * by DriverApplicationController::store() to the applicant's fleet owner
 * the moment a driver application is submitted.
 */
class DriverApplicationSubmittedNotification extends Notification
{
    public function __construct(public DriverProfile $driverProfile) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'type' => 'driver_application_submitted',
            'title' => 'New driver application',
            // No identifying numbers here: notifications are stored in plaintext.
            'message' => "{$this->driverProfile->user?->name} applied to drive.",
            'driver_profile_id' => $this->driverProfile->id,
            'url' => Route::has('fleet.drivers.show') ? route('fleet.drivers.show', $this->driverProfile->id) : route('drivers.show', $this->driverProfile),
        ];
    }
}
