<?php

namespace App\Domain\Business\Notifications;

use App\Domain\Business\Models\BusinessMember;
use App\Support\Ui\LocalTime;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The invitation email; the link carries the one-time token (only its hash is stored). *
 * EA-3 (E-05/E-08): queued, so an SMTP failure is retried and recorded in failed_jobs instead of
 * turning the request that caused it into a 500 after its database write.
 */
class MemberInvitedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public BusinessMember $member, public string $token) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $account = $this->member->account;

        return (new MailMessage)
            ->subject('Join '.$account->displayName().' on Dot.Ehail')
            ->line($account->displayName().' added you to its Dot.Ehail business account as '.strtolower($this->member->roleLabel()).'.')
            ->line('Sign in with this email address ('.$this->member->email.') and accept the invitation. It expires on '.$this->member->invite_expires_at?->copy()->setTimezone(LocalTime::timezone())->format('j F Y').'.')
            ->action('Accept the invitation', route('business.invitations.show', $this->token));
    }
}
