<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;

/**
 * Configure shared Inertia behavior for routes migrated to Vue.
 */
final class HandleInertiaRequests extends Middleware
{
    /**
     * The root template loaded on the first Inertia page visit.
     *
     * @var string
     */
    protected $rootView = 'inertia';

    /** Require a fresh page before a stale tab can act on the replacement account. */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->hasSession() && $request->session()->get('auth.account_replaced')) {
            $inertia = $request->headers->has('X-Inertia');
            if (! $request->isMethodSafe() || $inertia) {
                $token = $request->header('X-CSRF-TOKEN');
                if (! $request->isMethodSafe()) {
                    $token = $request->input('_token') ?: $token;
                }
                if (! is_string($token) || ! hash_equals($request->session()->token(), $token)) {
                    if ($request->isMethod('GET') && $inertia) {
                        return Inertia::location($request->fullUrl());
                    }

                    abort(419);
                }
            }
        }

        return parent::handle($request, $next);
    }

    /**
     * Resolve the root template for the current Inertia request.
     */
    public function rootView(Request $request): string
    {
        if ($request->routeIs('marketing.pages.show') || $request->routeIs('privacy')) {
            return 'marketing.inertia';
        }

        return parent::rootView($request);
    }

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define props shared by every Inertia response.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        if ($request->routeIs('marketing.pages.show') || $request->routeIs('privacy')) {
            return [
                'auth' => [
                    'user' => null,
                ],
                'flash' => [
                    'status' => null,
                ],
            ];
        }

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user()?->only('id', 'name', 'email'),
            ],
            'flash' => [
                'status' => fn (): mixed => $request->session()->get('status'),
            ],
        ];
    }
}
