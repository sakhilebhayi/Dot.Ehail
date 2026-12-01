<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A security notice to the account holder, by email and in the app: a payout bank account was added or changed,
 * a sign-in from a new browser. Email matters most: whoever holds a stolen session controls the app, not the
 * mailbox. The text carries no account number (last four digits at most) and no location. R-46 security S-15/S-27.
 *
 * EA-3 (E-05/E-08): queued, so an SMTP failure is retried and recorded in failed_jobs instead of
 * turning the request that caused it into a 500 after its database write.
 */
class SecurityNoticeNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $kind,
        public string $title,
        public string $message,
        public ?string $url = null,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        // A notice to a bare address (account closure) has no in-app inbox.
        return $notifiable instanceof AnonymousNotifiable ? ['mail'] : ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('Dot.Ehail security notice: '.$this->title)
            ->line($this->message)
            ->line('If this was you, there is nothing to do. If it was not, sign in, change your password at InfoDot, and contact support straight away.');

        return $this->url !== null ? $mail->action('Review your account', $this->url) : $mail;
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'type' => 'security_'.$this->kind,
            'title' => $this->title,
            'message' => $this->message,
            'url' => $this->url,
        ];
    }
}
