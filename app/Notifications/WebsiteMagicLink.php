<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class WebsiteMagicLink extends Notification
{
    public function __construct(public readonly string $url, private readonly string $mailer) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage())->mailer($this->mailer)->subject('Your Foomake sign-in link')
            ->greeting('Sign in to Foomake')
            ->line('Use this secure link to open your account. The link can be used once and expires 15 minutes after it was requested.')
            ->action('Sign in to Foomake', $this->url)
            ->line('If you did not request this email, you can ignore it.');
    }
}
