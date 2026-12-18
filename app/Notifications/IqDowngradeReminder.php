<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\User;
use App\Support\Billing\CommercialStripeBilling;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Remind the verified merchant of the websites affected by the current priority order. */
final class IqDowngradeReminder extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly string $changeId)
    {
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** Revalidate user, tenant and the scheduled reduction at send time. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $channel === 'mail' && $this->forecast($notifiable) !== null;
    }

    /** Resolve exact URLs only after verifying who will receive them. */
    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage())->subject('Upcoming Foomake website deactivations');
        $forecast = $this->forecast($notifiable);
        if ($forecast === null) {
            return $message->line('Check Foomake for the current status of your website allocations.');
        }
        $date = Carbon::createFromTimestampUTC($forecast['effective_at'])->format('Y-m-d H:i:s') . ' UTC';
        $message->line("These websites are scheduled to lose premium access on $date:");
        foreach ($forecast['websites'] as $siteUrl) {
            $message->line($siteUrl);
        }

        return $message->line('You can change your production website priority in IQ before renewal.');
    }

    /** Build a current forecast for the approved change's initiating billing administrator. */
    public function forecast(object $recipient): ?array
    {
        if (! $recipient instanceof User || ! $recipient->hasVerifiedEmail()
            || ! ($recipient->hasRole('admin') || $recipient->can('billing-subscription-manage'))) {
            return null;
        }
        $change = DB::table('iq_billing_changes')->where('id', $this->changeId)->where('user_id', $recipient->id)
            ->where('tenant_id', $recipient->tenant_id)->where('state', 'scheduled')->first();
        if (! $change || $change->confirmation_digest === null || (int) $change->effective_at <= now()->timestamp) {
            return null;
        }
        $agreement = DB::table('commercial_billing_agreements')->where('id', $change->agreement_id)
            ->where('tenant_id', $recipient->tenant_id)->first();
        $reduction = $agreement ? CommercialStripeBilling::pendingSeatReduction($agreement) : null;
        if ($reduction === null || $reduction['effective_at'] !== (int) $change->effective_at) {
            return null;
        }
        $websites = CommercialStripeBilling::seatAllocations($agreement)->where('site.environment', 'production')
            ->pluck('site.site_url')->slice($reduction['quantity'])->values()->all();

        return $websites === [] ? null : ['effective_at' => $reduction['effective_at'], 'websites' => $websites];
    }
}
