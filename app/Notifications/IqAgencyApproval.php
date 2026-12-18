<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Send the verified agency administrator back to Foomake to review the stored request. */
final class IqAgencyApproval extends Notification
{
    public function __construct(public readonly string $url)
    {
    }

    /** Deliver the approval to the administrator's verified email address. */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** Keep client and website information out of the email body. */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage())
            ->subject('Approve your Foomake agency change')
            ->line('Review the change on Foomake before approving it. This link expires in 10 minutes.')
            ->action('Review agency change', $this->url);
    }
}
