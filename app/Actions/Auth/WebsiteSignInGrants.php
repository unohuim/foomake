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

    private const ROTATIONS = 'iq_website_verification_rotations';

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
        $record = DB::table('iq_human_sessions')->where('website_token_digest', hash('sha256', $token))->first();

        return $this->verifiedIdentity($record) ? $record : null;
    }

    /** Rotate a remembered identity and issue one browser-bound grant in the same transaction. */
    public function rotateWebsiteGrant(string $token, string $challenge, string $origin, string $key): array
    {
        $old = hash('sha256', $token);
        $request = hash('sha256', json_encode([$key, $challenge, $origin], JSON_THROW_ON_ERROR));
        $secret = (string) config('app.key');
        $next = hash_hmac('sha256', 'iq-website-rotation:' . $token . ':' . $request, $secret);
        $grant = hash_hmac('sha256', 'iq-website-grant:' . $token . ':' . $request, $secret);
        $sessions = DB::table('iq_human_sessions');
        $rotations = DB::table(self::ROTATIONS);
        $id = (clone $sessions)->where('website_token_digest', $old)->value('challenge_id')
            ?? (clone $rotations)->where('spent_digest', $old)->value('challenge_id');

        return DB::transaction(function () use ($sessions, $rotations, $id, $old, $request, $next, $grant, $challenge, $origin): array {
            $family = (clone $sessions)->where('challenge_id', $id);
            $human = $id ? (clone $family)->lockForUpdate()->first() : null;
            if (! $this->verifiedIdentity($human)) {
                return ['status' => 403];
            }
            if (! hash_equals($human->website_token_digest, $old)) {
                $spent = (clone $rotations)->where('spent_digest', $old)->where('challenge_id', $id)->first();
                if (! $spent) {
                    return ['status' => 403];
                }
                if (! hash_equals($spent->request_digest, $request)) {
                    $family->update(['website_revoked_at' => now()->timestamp]);

                    return ['status' => 403];
                }

                return hash_equals($human->website_token_digest, hash('sha256', $next))
                    ? $this->rotationResponse($next, $grant)
                    : ['status' => 409];
            }

            if ($this->issueIq($human, $challenge, $origin, true, $grant) === null) {
                return ['status' => 409];
            }
            $rotations->insert(['spent_digest' => $old, 'challenge_id' => $id, 'request_digest' => $request]);
            $family->update(['website_token_digest' => hash('sha256', $next), 'website_rotation_required' => true]);

            return $this->rotationResponse($next, $grant);
        }, 3);
    }

    private function rotationResponse(string $next, string $grant): array
    {
        $expiry = DB::table(self::TABLE)->where('digest', hash('sha256', $grant))->whereNull('used_at')->value('expires_at');
        $remaining = $expiry ? max(0, strtotime($expiry) - now()->timestamp) : 0;

        return ['status' => 201, 'verification_token' => $next, 'grant' => $remaining > 0 ? $grant : null, 'expires_in' => $remaining];
    }

    private function verifiedIdentity(?object $record): bool
    {
        $user = $record && $record->revoked_at === null && $record->website_revoked_at === null
            ? User::query()->find($record->user_id) : null;

        return $user && $user->hasVerifiedEmail() && (int) $user->tenant_id === (int) $record->tenant_id
            && hash_equals($record->website_email_digest ?? '', hash('sha256', Str::lower($user->email)));
    }

    /** Bind a one-minute grant to the live human session and the exact browser challenge. */
    public function issueIq(object $human, string $challenge, string $origin, bool $websiteOnly = false, ?string $secret = null): ?string
    {
        $browser = hash('sha256', $challenge);
        if (self::origin($human->site_url) !== $origin || Cache::store('database')->get('iq-sign-in:' . $browser) !== $origin) {
            return null;
        }

        $secret ??= bin2hex(random_bytes(32));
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
                if (! $human || $human->revoked_at !== null || $human->website_revoked_at !== null
                    || ($grant->purpose === 'iq' && (int) $human->expires_at <= now()->timestamp)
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
