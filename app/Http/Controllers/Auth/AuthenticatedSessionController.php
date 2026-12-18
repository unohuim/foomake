<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Marketing\LinkVisitorAttributionToUserAction;
use App\Http\Controllers\Controller;
use App\Http\Middleware\CaptureVisitorAttribution;
use App\Http\Requests\Auth\LoginRequest;
use App\Support\Billing\TenantBillingEntitlement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request, LinkVisitorAttributionToUserAction $linkAttribution): RedirectResponse|Response
    {
        $request->authenticate();

        $request->session()->regenerate();

        $user = $request->user();

        if ($user !== null) {
            $linkAttribution->execute(
                $request->cookies->get(CaptureVisitorAttribution::COOKIE_NAME),
                $user,
            );
        }

        $tenant = $user?->tenant;
        $landing = $tenant && app(TenantBillingEntitlement::class)->hasAccess($tenant)
            ? 'dashboard'
            : 'iq.index';

        $response = redirect()->intended(route($landing, absolute: false));

        if ($request->headers->has('X-Inertia')) {
            return Inertia::location($response->getTargetUrl());
        }

        return $response;
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}
