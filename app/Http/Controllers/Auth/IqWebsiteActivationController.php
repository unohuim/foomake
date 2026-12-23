<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Actions\Auth\DeliverIqWebsiteAccountEmails;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

final class IqWebsiteActivationController extends Controller
{
    /** Open the activation form without consuming the link. */
    public function show(Request $request, string $notice, int $revision): Response
    {
        return $this->activationForm($request, $this->eligibleUser($request, $notice, $revision));
    }

    /** Consume the active link and log the merchant into their existing tenant. */
    public function activate(Request $request, string $notice, int $revision): Response|RedirectResponse
    {
        if (! $request->hasValidSignature()) {
            return $this->activationForm($request, null);
        }
        $data = $request->validate([
            'password' => ['required', 'string', 'max:72', 'confirmed', Password::min(12)],
        ]);
        if (strlen($data['password']) > 72) {
            throw \Illuminate\Validation\ValidationException::withMessages(['password' => __('Use 72 bytes or fewer.')]);
        }
        $user = DB::transaction(function () use ($request, $notice, $revision, $data): ?User {
            $user = $this->eligibleUser($request, $notice, $revision, lock: true);
            if ($user) {
                $user->forceFill([
                    'password' => $data['password'], 'website_activation_pending' => false,
                    'email_verified_at' => $user->email_verified_at ?? now(),
                    'remember_token' => Str::random(60),
                ])->save();
            }

            return $user;
        }, 3);
        if (! $user) {
            return $this->activationForm($request, null);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect()->route('iq.index')->with('status', __('Your Foomake account is active.'));
    }

    /** Show the public resend form. */
    public function resendForm(): Response
    {
        return response()->view('auth.iq-website-activation', ['resending' => true, 'email' => null])
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    /** Queue a replacement only for a pending account that successfully connected a website. */
    public function resend(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:254']]);
        $user = User::query()->where('website_activation_pending', true)
            ->whereRaw('LOWER(email) = ?', [Str::lower($data['email'])])->first();
        if ($user && $user->hasVerifiedEmail()) {
            DB::table(DeliverIqWebsiteAccountEmails::TABLE)->where('deduplication_key', 'activation:' . $user->id)
                ->where('requested_at', '<=', now()->subMinute())->update([
                    'revision' => DB::raw('revision + 1'), 'requested_at' => now(),
                    'available_at' => now(), 'sent_at' => null, 'attempts' => 0,
                ]);
        }

        return redirect()->route('website-activation.resend-form')
            ->with('status', __('If that address has an account awaiting activation, we’ll email a new link.'));
    }

    /** Match the signed request to the current revision and unused account activation. */
    private function eligibleUser(Request $request, string $notice, int $revision, bool $lock = false): ?User
    {
        if (! $request->hasValidSignature()) {
            return null;
        }
        $messages = DB::table(DeliverIqWebsiteAccountEmails::TABLE)->where('id', $notice)
            ->where('kind', 'activation')->where('revision', $revision);
        $message = ($lock ? $messages->lockForUpdate() : $messages)->first();
        if (! $message) {
            return null;
        }

        $users = User::query()->whereKey($message->user_id)->where('website_activation_pending', true)
            ->whereNotNull('email_verified_at');

        return ($lock ? $users->lockForUpdate() : $users)->first();
    }

    /** Keep activation URLs out of referrers, analytics and shared caches. */
    private function activationForm(Request $request, ?User $user): Response
    {
        return response()->view('auth.iq-website-activation', [
            'email' => $user?->email, 'action' => $request->fullUrl(), 'resending' => false,
        ], $user ? 200 : 410)
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
