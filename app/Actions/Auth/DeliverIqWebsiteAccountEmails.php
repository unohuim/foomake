<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Models\User;
use App\Notifications\IqWebsiteAccountEmail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/** Record connection mail in the enrollment transaction and deliver it independently. */
final class DeliverIqWebsiteAccountEmails
{
    public const TABLE = 'iq_website_account_emails';

    /** Store one initial event for a new account or an established account's newly connected website. */
    public function record(User $user, string $installation, string $url): void
    {
        $pending = $user->website_activation_pending;
        $now = now();
        DB::table(self::TABLE)->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'deduplication_key' => $pending ? 'activation:' . $user->id : 'connection:' . $user->id . ':' . $installation,
            'user_id' => $user->id,
            'kind' => $pending ? 'activation' : 'connection',
            'site_url' => $url,
            'requested_at' => $now,
            'available_at' => $now,
        ]);
    }

    /** Keep one queued activation notice and replace only a previously sent link outside its cooldown. */
    public function requestReplacement(int $userId): bool
    {
        $notice = DB::table(self::TABLE)->where('deduplication_key', 'activation:' . $userId);
        $queued = (clone $notice)->whereNotNull('sent_at')
            ->where('requested_at', '<=', now()->subMinute())->update([
                'revision' => DB::raw('revision + 1'), 'requested_at' => now(),
                'available_at' => now(), 'sent_at' => null, 'attempts' => 0,
            ]);

        return $queued > 0 || $notice->whereNull('sent_at')->whereNotNull('available_at')->exists();
    }

    /** Send ready messages with a retry delay after a provider failure. */
    public function deliver(): void
    {
        $mailer = (string) config('mail.default');
        $transport = config('mail.mailers.' . $mailer . '.transport');
        if (! in_array($transport, ['smtp', 'ses', 'ses-v2', 'postmark', 'resend', 'sendmail'], true)
            && ! ($transport === 'array' && app()->environment(['local', 'testing']))) {
            return;
        }

        $ids = DB::table(self::TABLE)->whereNull('sent_at')->where('available_at', '<=', now())
            ->orderBy('available_at')->limit(50)->pluck('id');
        foreach ($ids as $id) {
            $lock = Cache::lock('iq-website-account-email:' . $id, 120);
            if (! $lock->get()) {
                continue;
            }

            try {
                $this->send($id, $mailer);
            } finally {
                $lock->release();
            }
        }
    }

    /** Send the checked revision and never mark a newer resend as delivered. */
    private function send(string $id, string $mailer): void
    {
        $record = DB::table(self::TABLE)->where('id', $id)->whereNull('sent_at')
            ->where('available_at', '<=', now())->first();
        if (! $record) {
            return;
        }
        $update = DB::table(self::TABLE)->where('id', $id)->where('revision', $record->revision);
        $user = User::query()->find($record->user_id);
        $activation = $record->kind === 'activation';
        if (! $user || ! $user->hasVerifiedEmail() || $activation !== $user->website_activation_pending) {
            $update->update(['available_at' => null]);

            return;
        }

        $actionUrl = $activation
            ? URL::temporarySignedRoute('website-activation.show', now()->addDay(), [
                'notice' => $id, 'revision' => $record->revision,
            ])
            : url('/login');

        try {
            Notification::route('mail', $user->email)->notify(new IqWebsiteAccountEmail(
                $user->email, $record->site_url, $actionUrl, $activation, $mailer
            ));
        } catch (Throwable $exception) {
            $update->update([
                'attempts' => (int) $record->attempts + 1,
                'available_at' => now()->addMinutes(min(60, 2 ** min(6, (int) $record->attempts))),
            ]);
            logger()->warning('IQ website account email delivery failed.', [
                'notice' => $id, 'failure' => $exception::class,
            ]);

            return;
        }

        $update->update(['sent_at' => now()]);
    }
}
