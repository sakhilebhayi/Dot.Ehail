<?php

namespace App\Domain\Business\Notifications;

use App\Domain\Business\BusinessClock;
use App\Domain\Business\Models\BusinessApproval;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells the requester the approver's answer. *
 * EA-3 (E-05/E-08): queued, so an SMTP failure is retried and recorded in failed_jobs instead of
 * turning the request that caused it into a 500 after its database write.
 */
class ApprovalDecidedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public BusinessApproval $approval) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $a = $this->approval;
        $message = (new MailMessage)->subject($a->status === BusinessApproval::APPROVED ? 'Your business ride was approved' : 'Your business ride was declined');

        if ($a->status === BusinessApproval::APPROVED) {
            $message->line('Book it before '.$a->use_by?->setTimezone(BusinessClock::timezone())->format('H:i').'. Get a fresh fare and choose the business profile; the approval is used for that ride.');
        } else {
            $message->line('The approver declined this ride.');
        }

        if ($a->decision_note) {
            $message->line('Note: '.$a->decision_note);
        }

        return $message;
    }
}
