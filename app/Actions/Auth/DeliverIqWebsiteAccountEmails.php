<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Models\User;
use App\Notifications\IqWebsiteAccountEmail;
use App\Support\Billing\IqDeclaredSite;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/** Record connection mail in the enrollment transaction and deliver it independently. */
final class DeliverIqWebsiteAccountEmails
{
    public const TABLE = 'iq_website_account_emails';

    /** Queue one welcome at the first successful IQ email exchange. */
    public function welcome(User $user, string $url): void
    {
        $this->recordMessage($user, 'welcome:' . $user->id, 'welcome', IqDeclaredSite::canonical($url) ?? $url);
    }

    /** Confirm an additional connection without duplicating the initial welcome. */
    public function record(User $user, string $installation, string $url): void
    {
        if (DB::table(self::TABLE)->where('deduplication_key', 'welcome:' . $user->id)->where('site_url', $url)->exists()) {
            return;
        }

        $this->recordMessage($user, 'connection:' . $user->id . ':' . $installation, 'connection', $url);
    }

    private function recordMessage(User $user, string $key, string $kind, string $url): void
    {
        $now = now();
        DB::table(self::TABLE)->insertOrIgnore([
            'id' => (string) Str::uuid(), 'deduplication_key' => $key, 'user_id' => $user->id,
            'kind' => $kind, 'site_url' => $url, 'requested_at' => $now, 'available_at' => $now,
        ]);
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
        $welcome = in_array($record->kind, ['welcome', 'activation'], true);
        if (! $user || ! $user->hasVerifiedEmail()) {
            $update->update(['available_at' => null]);

            return;
        }

        try {
            Notification::route('mail', $user->email)->notify(new IqWebsiteAccountEmail(
                $user->email, $record->site_url, $welcome, $mailer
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
