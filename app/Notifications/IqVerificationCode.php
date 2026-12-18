<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Deliver an IQ email challenge without creating a browser login link. */
final class IqVerificationCode extends Notification
{
    public function __construct(public readonly string $code, private readonly string $mailer)
    {
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** Render the same message for any email address. */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage())
            ->mailer($this->mailer)
            ->subject('Your Foomake verification code')
            ->line("Enter {$this->code} in IQ to verify your email.")
            ->line('The code expires in 10 minutes. If you did not request it, you can ignore this email.');
    }
}
