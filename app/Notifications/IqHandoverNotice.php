<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Http\Controllers\IqHandoverController;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Deliver site-specific transition messages without disclosing other client or billing records. */
final class IqHandoverNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly string $handoverId, private readonly string $kind)
    {
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** Verify the destination of the message again in the worker. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        $row = DB::table('iq_client_handovers')->where('id', $this->handoverId)->first();
        if ($channel !== 'mail' || ! $row) {
            return false;
        }
        if ($this->kind === 'released') {
            return $notifiable instanceof User && $notifiable->hasVerifiedEmail() && $notifiable->hasRole('admin')
                && (int) $notifiable->id === (int) $row->started_by && (int) $notifiable->tenant_id === (int) $row->source_tenant_id;
        }
        $address = $notifiable->routeNotificationFor('mail');

        return is_string($address) && hash_equals(Str::lower(Crypt::decryptString($row->recipient_email)), Str::lower($address))
            && $row->paid_at === null && ($this->kind === 'expired' ? (int) $row->expires_at <= now()->timestamp
                : (int) $row->expires_at > now()->timestamp);
    }

    /** Give the recipient their invitation only through their addressed email. */
    public function toMail(object $notifiable): MailMessage
    {
        $row = DB::table('iq_client_handovers')->where('id', $this->handoverId)->firstOrFail();
        $date = Carbon::createFromTimestampUTC((int) $row->expires_at)->format('Y-m-d H:i:s') . ' UTC';
        $message = (new MailMessage())->subject(match ($this->kind) {
            'released' => 'Foomake released an agency website seat',
            'expired' => 'Your Foomake licensing transition ended',
            default => 'Take over your Foomake plugin licensing',
        })->line('Website: ' . $row->site_url);
        if ($row->product_snapshot !== null) {
            if ($this->kind === 'released') {
                return $message->subject('Your agency seats have been released')->line('All affected products transferred to the client together.');
            }
            if ($this->kind === 'expired') {
                return $message->subject('Website handover invitation expired')->line('The invitation expired without moving any product assignments.');
            }
            $message->line('Your agency keeps all assignments until you accept every product together with sufficient paid capacity.');
        }
        if ($this->kind === 'invitation') {
            return $message->line("Your licensing transition ends on $date.")
                ->line('Open IQ by Foomake in WordPress, sign in with this email and enter the following handover code.')
                ->line(IqHandoverController::invitationToken($row->id));
        }

        return $message->line($this->kind === 'released'
            ? "The agency seat is available. The client licensing transition ends on $date."
            : "The licensing transition ended on $date. Website configurations and history were preserved.");
    }

    /** Record delivered recipient notices using the handover's durable audit record. */
    public function afterSending(object $notifiable, string $channel, mixed $response): void
    {
        if ($channel !== 'mail' || $this->kind === 'released') {
            return;
        }
        $column = $this->kind === 'expired' ? 'expiration_notified_at' : 'transition_notified_at';
        DB::table('iq_client_handovers')->where('id', $this->handoverId)->whereNull($column)
            ->update([$column => now()->timestamp]);
    }
}
