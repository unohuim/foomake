<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Email the verified account after its website connection commits. */
final class IqWebsiteAccountEmail extends Notification
{
    public function __construct(
        public readonly string $email,
        public readonly string $website,
        public readonly bool $welcome,
        private readonly string $mailer
    ) {
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** Render a Foomake-branded transactional message and plain-text alternative. */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage())
            ->mailer($this->mailer)
            ->subject($this->welcome ? 'Welcome to Foomake' : 'Your website is connected to Foomake')
            ->view(['emails.iq-website-account', 'emails.iq-website-account-text'], [
                'email' => $this->email, 'website' => $this->website,
                'actionUrl' => url('/login'), 'welcome' => $this->welcome,
                'supportUrl' => route('iq.index', ['section' => 'support']),
            ]);
    }
}
