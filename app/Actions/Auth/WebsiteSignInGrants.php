<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Models\User;
use App\Notifications\WebsiteMagicLink;
use App\Support\Billing\IqDeclaredSite;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

final class WebsiteSignInGrants
{
    private const TABLE = 'website_sign_in_grants';

    /** Queue an indistinguishable request before resolving the verified address. */
    public function queueMagic(string $email): void
    {
        $secret = bin2hex(random_bytes(32));
        DB::table(self::TABLE)->insert([
            'digest' => hash('sha256', $secret), 'purpose' => 'magic',
            'delivery' => Crypt::encryptString(json_encode([$email, $secret], JSON_THROW_ON_ERROR)),
            'available_at' => now(), 'expires_at' => now()->addMinutes(15),
        ]);
    }

    /** Store a bootstrap challenge issued to the first-party browser. */
    public function issueBrowserChallenge(string $origin): string
    {
        $challenge = bin2hex(random_bytes(32));
        Cache::store('database')->put('iq-sign-in:' . hash('sha256', $challenge), $origin, now()->addMinutes(5));

        return $challenge;
    }

    /** Resolve a website-only verification without accepting it as a commercial session. */
    public function websiteVerification(string $token): ?object
    {
        $record = DB::table('iq_human_sessions')->where('website_token_digest', hash('sha256', $token))
            ->whereNull('revoked_at')->where('website_expires_at', '>', now()->timestamp)->first();
        $user = $record ? User::query()->find($record->user_id) : null;

        return $user && $user->hasVerifiedEmail() && (int) $user->tenant_id === (int) $record->tenant_id
            && hash_equals($record->website_email_digest, hash('sha256', Str::lower($user->email))) ? $record : null;
    }

    /** Bind a one-minute grant to the live human session and the exact browser challenge. */
    public function issueIq(object $human, string $challenge, string $origin, bool $websiteOnly = false): ?string
    {
        $browser = hash('sha256', $challenge);
        if (self::origin($human->site_url) !== $origin || Cache::store('database')->get('iq-sign-in:' . $browser) !== $origin) {
            return null;
        }

        $secret = bin2hex(random_bytes(32));
        $user = User::query()->find($human->user_id);
        if (! $user || ! $user->hasVerifiedEmail() || (int) $user->tenant_id !== (int) $human->tenant_id) {
            return null;
        }
        $emailDigest = hash('sha256', Str::lower($user->email));
        if ($websiteOnly && ! hash_equals($human->website_email_digest, $emailDigest)) {
            return null;
        }
        $inserted = DB::table(self::TABLE)->insertOrIgnore([
            'digest' => hash('sha256', $secret), 'purpose' => $websiteOnly ? 'iq-web' : 'iq',
            'user_id' => $user->id, 'tenant_id' => $human->tenant_id,
            'email_digest' => $emailDigest,
            'human_session_id' => $human->challenge_id, 'browser_digest' => $browser,
            'expires_at' => now()->addSeconds(60),
        ]);

        return $inserted === 1 ? $secret : null;
    }

    /** Atomically consume a proof after rechecking identity, tenant, session and browser binding. */
    public function consume(string $secret, string $purpose, ?string $challenge, ?int $signedIn): ?User
    {
        return DB::transaction(function () use ($secret, $purpose, $challenge, $signedIn): ?User {
            $query = DB::table(self::TABLE)->where('digest', hash('sha256', $secret))
                ->whereIn('purpose', $purpose === 'iq' ? ['iq', 'iq-web'] : [$purpose])->whereNull('used_at')->where('expires_at', '>', now());
            $grant = $query->lockForUpdate()->first();
            if (! $grant || ! $grant->user_id || ($signedIn !== null && $signedIn !== (int) $grant->user_id)) {
                return null;
            }
            $user = User::query()->find($grant->user_id);
            if (! $user || ! $user->hasVerifiedEmail() || (int) $grant->tenant_id !== (int) $user->tenant_id
                || ! hash_equals($grant->email_digest, hash('sha256', Str::lower($user->email)))) {
                return null;
            }
            if ($purpose === 'iq') {
                if (! $challenge || ! hash_equals($grant->browser_digest, hash('sha256', $challenge))) {
                    return null;
                }
                $human = DB::table('iq_human_sessions')->where('challenge_id', $grant->human_session_id)->first();
                $expires = $grant->purpose === 'iq-web' ? ($human->website_expires_at ?? 0) : ($human->expires_at ?? 0);
                if (! $human || $human->revoked_at !== null || (int) $expires <= now()->timestamp
                    || (int) $human->user_id !== $user->id || (int) $human->tenant_id !== (int) $user->tenant_id
                    || ($grant->purpose === 'iq-web' && ! hash_equals($human->website_email_digest ?? '', $grant->email_digest))) {
                    return null;
                }
            }

            return $query->update(['used_at' => now(), 'delivery' => null, 'available_at' => null]) === 1 ? $user : null;
        }, 3);
    }

    /** Return the normalized HTTP origin with no path or destination lookup. */
    public static function origin(string $url): ?string
    {
        $canonical = IqDeclaredSite::canonical($url);

        return $canonical && preg_match('~\Ahttps?://[^/]+~', $canonical, $matches) ? $matches[0] : null;
    }

    /** Deliver queued mail using the configured transactional transport. */
    public function deliver(): void
    {
        DB::table(self::TABLE)->where('expires_at', '<=', now())->delete();
        $mailer = (string) config('mail.default');
        $transport = config('mail.mailers.' . $mailer . '.transport');
        if (! in_array($transport, ['smtp', 'ses', 'ses-v2', 'postmark', 'resend', 'sendmail'], true)
            && ! ($transport === 'array' && app()->environment(['local', 'testing']))) {
            return;
        }

        $ids = DB::table(self::TABLE)->where('purpose', 'magic')->whereNotNull('delivery')
            ->where('available_at', '<=', now())->orderBy('available_at')->limit(50)->pluck('digest');
        foreach ($ids as $id) {
            $lock = Cache::store('database')->lock('website-magic-mail:' . $id, 120);
            if (! $lock->get()) {
                continue;
            }
            try {
                $this->deliverMagic($id, $mailer);
            } catch (Throwable $error) {
                DB::table(self::TABLE)->where('digest', $id)->update(['available_at' => now()->addMinute()]);
                logger()->warning('Website magic link delivery failed.', ['failure' => $error::class]);
            } finally {
                $lock->release();
            }
        }
    }

    private function deliverMagic(string $id, string $mailer): void
    {
        $query = DB::table(self::TABLE)->where('digest', $id)->whereNotNull('delivery')
            ->whereNull('used_at')->where('expires_at', '>', now());
        $grant = $query->first();
        if (! $grant) {
            return;
        }
        [$address, $secret] = json_decode(Crypt::decryptString($grant->delivery), true, flags: JSON_THROW_ON_ERROR);
        $user = User::query()->whereRaw('LOWER(email) = ?', [$address])->whereNotNull('email_verified_at')->first();
        if ($user) {
            $query->update([
                'user_id' => $user->id, 'tenant_id' => $user->tenant_id,
                'email_digest' => hash('sha256', $address),
            ]);
            Notification::route('mail', $user->email)->notify(new WebsiteMagicLink(
                route('website.magic.open') . '#' . $secret,
                $mailer,
            ));
        }

        $query->update(['delivery' => null, 'available_at' => null]);
    }
}
