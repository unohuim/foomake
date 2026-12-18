<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Marketing\LinkVisitorAttributionToUserAction;
use App\Http\Controllers\Controller;
use App\Http\Middleware\CaptureVisitorAttribution;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class RegisteredUserController extends Controller
{
    /**
     * Handle an incoming registration request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request, LinkVisitorAttributionToUserAction $linkAttribution): RedirectResponse|Response
    {
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $user = DB::transaction(function () use ($request): User {
            $tenant = Tenant::create([
                'tenant_name' => $request->name . "'s Organization",
            ]);

            $user = User::create([
                'tenant_id' => $tenant->id,
                'name' => $request->name,
                'email' => $request->email,
                'password' => Hash::make($request->password),
            ]);

            $adminRole = Role::firstOrCreate(['name' => 'admin']);
            $user->roles()->syncWithoutDetaching([$adminRole->id]);

            return $user;
        });

        $linkAttribution->execute(
            $request->cookies->get(CaptureVisitorAttribution::COOKIE_NAME),
            $user,
        );

        event(new Registered($user));

        Auth::login($user);

        $request->session()->regenerate();

        $workspaceUrl = route('iq.index', absolute: false);

        if ($request->headers->has('X-Inertia')) {
            return Inertia::location($workspaceUrl);
        }

        return redirect($workspaceUrl);
    }
}
