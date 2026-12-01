<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * One place that sends a security notice and never lets it fail the action that caused it (EA-3, E-06).
 * The notice is queued (SecurityNoticeNotification is ShouldQueue), so an SMTP failure is retried.
 */
final class SecurityNotices
{
    public static function send(User $user, string $kind, string $title, string $message, ?string $url = null): void
    {
        try {
            $user->notify(new SecurityNoticeNotification($kind, $title, $message, $url));
        } catch (Throwable $e) {
            Log::warning('Could not queue a security notice.', ['kind' => $kind, 'user_id' => $user->id, 'error' => class_basename($e)]);
        }
    }

    /** To an address only (the account is about to be anonymised, so there is no in-app copy). */
    public static function sendToAddress(string $email, string $kind, string $title, string $message): void
    {
        try {
            Notification::route('mail', $email)->notify(new SecurityNoticeNotification($kind, $title, $message));
        } catch (Throwable $e) {
            Log::warning('Could not queue a security notice.', ['kind' => $kind, 'error' => class_basename($e)]);
        }
    }
}
