<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Actions\Auth\WebsiteSignInGrants;
use App\Http\Controllers\Controller;
use App\Support\Billing\TenantBillingEntitlement;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class WebsiteSignInController extends Controller
{
    /** The public response never reveals whether an account was found. */
    public function requestMagic(Request $request, WebsiteSignInGrants $grants): JsonResponse
    {
        $input = $request->validate(['email' => ['required', 'string', 'email', 'max:254']]);
        $email = Str::lower($input['email']);
        $fingerprint = hash_hmac('sha256', $email, (string) config('app.key'));
        $cache = Cache::store('database');
        $this->limitBrowser($request, 'magic-request', 10);
        if ($cache->add('magic-email:' . $fingerprint, true, 60)) {
            (new RateLimiter($cache))->attempt('magic-hour:' . $fingerprint, 5, fn () => $grants->queueMagic($email), 3600);
        }

        return response()->json(['requested' => true, 'retry_after' => 60], 202)->header('Cache-Control', 'no-store');
    }

    public function magic(): Response
    {
        return $this->landing('magic');
    }

    /** Open IQ sign-in in a publisher tab and bind its challenge to this browser session. */
    public function iq(Request $request, WebsiteSignInGrants $grants): Response
    {
        $this->limitBrowser($request, 'iq-open', 30);
        $origin = $request->query('origin');
        abort_unless(is_string($origin) && WebsiteSignInGrants::origin($origin) === $origin
            && (str_starts_with($origin, 'https://') || preg_match('~^http://(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]+)?$~D', $origin)), 400);
        $challenge = $grants->issueBrowserChallenge($origin);
        $request->session()->put('iq_browser_sign_in', ['value' => $challenge, 'expires' => now()->addMinutes(5)->timestamp]);

        return $this->landing('iq', $origin, $challenge);
    }

    public function consumeMagic(Request $request, WebsiteSignInGrants $grants): JsonResponse
    {
        return $this->consume($request, $grants, 'magic');
    }

    public function consumeIq(Request $request, WebsiteSignInGrants $grants): JsonResponse
    {
        return $this->consume($request, $grants, 'iq');
    }

    private function consume(Request $request, WebsiteSignInGrants $grants, string $purpose): JsonResponse
    {
        $this->limitBrowser($request, $purpose . '-consume', 20);
        $input = $request->validate(['grant' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D']]);
        $binding = $request->session()->get('iq_browser_sign_in');
        $challenge = ($binding['expires'] ?? 0) > now()->timestamp ? $binding['value'] : null;
        $user = $grants->consume($input['grant'], $purpose, $challenge);
        if (! $user) {
            return response()->json(['code' => 'link_unavailable'], 410)->header('Cache-Control', 'no-store');
        }

        $guard = Auth::guard('web');
        if ($guard->check() && (int) $guard->id() !== (int) $user->getAuthIdentifier()) {
            $guard->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->put('auth.account_replaced', true);
        }

        $request->session()->forget(['iq_browser_sign_in', 'auth.password_confirmed_at', 'url.intended']);
        $guard->login($user);
        $request->session()->regenerate();
        $route = app(TenantBillingEntitlement::class)->allowsMrpFor($user) ? 'dashboard' : 'iq.index';

        return response()->json(['redirect' => route($route, absolute: false)])->header('Cache-Control', 'no-store');
    }

    /** Enforce browser limits across PHP workers even when the default cache is request-local. */
    private function limitBrowser(Request $request, string $action, int $maximum): void
    {
        $limits = new RateLimiter(Cache::store('database'));
        $key = 'website-sign-in:' . $action . ':' . hash('sha256', (string) $request->ip());
        abort_if($limits->tooManyAttempts($key, $maximum), 429, __('Too many requests.'), [
            'Retry-After' => (string) $limits->availableIn($key),
        ]);
        $limits->hit($key, 60);
    }

    private function landing(string $purpose, ?string $origin = null, ?string $challenge = null): Response
    {
        $nonce = base64_encode(random_bytes(24));

        return response()->view('auth.website-sign-in', compact('purpose', 'origin', 'challenge', 'nonce'))
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer')
            ->header('X-Frame-Options', 'DENY')
            ->header('Content-Security-Policy', "default-src 'none'; script-src 'nonce-{$nonce}'; style-src 'nonce-{$nonce}'; connect-src 'self'; form-action 'none'; frame-ancestors 'none'; base-uri 'none'");
    }
}
