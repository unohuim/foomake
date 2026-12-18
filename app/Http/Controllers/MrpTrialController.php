<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Support\Billing\TenantBillingEntitlement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Activate the tenant's explicitly requested MRP trial.
 */
final class MrpTrialController extends Controller
{
    /**
     * Recheck current human authorization and start a previously unused trial once.
     */
    public function store(Request $request, TenantBillingEntitlement $entitlement): RedirectResponse
    {
        Gate::authorize('billing-subscription-manage');
        abort_unless($request->user()->tenant_id, 403);

        if (! $request->user()->hasVerifiedEmail()) {
            return redirect()->route('verification.notice');
        }

        $request->validate([
            'password' => ['required', 'current_password:web'],
        ]);

        DB::transaction(function () use ($request, $entitlement): void {
            $tenant = Tenant::query()->lockForUpdate()->findOrFail($request->user()->tenant_id);
            abort_if(
                $tenant->trial_ends_at !== null || $entitlement->hasAccess($tenant),
                409,
                __('An MRP trial is not available for this workspace.')
            );

            $tenant->forceFill(['trial_ends_at' => now()->addDays(7)])->save();
        }, 3);

        return redirect()->route('dashboard');
    }
}
