<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Confirm receipt without copying case details or attachments into email. */
final class IqSupportConfirmation extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly string $caseId, private readonly string $addressDigest)
    {
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** Suppress stale mail after case expiry, membership loss or an account address change. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $channel === 'mail' && $notifiable instanceof User && $notifiable->hasVerifiedEmail()
            && hash_equals($this->addressDigest, self::digestAddress($notifiable->email))
            && DB::table('iq_support_submissions')->where('id', $this->caseId)
                ->where('tenant_id', $notifiable->tenant_id)
                ->where(fn ($query) => $query->whereNull('retain_until')->orWhere('retain_until', '>', now()->timestamp))->exists();
    }

    /** Bind a queued receipt to the currently verified address without storing the address in the job. */
    public static function digestAddress(string $email): string
    {
        return hash_hmac('sha256', 'iq-support-confirmation:' . Str::lower($email), (string) config('app.key'));
    }

    /** Provide a minimal administrative receipt. */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage())
            ->subject('Foomake received your support request')
            ->line('Your support request has been received.')
            ->line('Reference: ' . $this->caseId);
    }
}
