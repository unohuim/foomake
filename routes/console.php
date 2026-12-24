<?php

use App\Actions\Auth\DeliverIqWebsiteAccountEmails;
use App\Actions\Auth\WebsiteSignInGrants;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\IqDowngradeReminder;
use App\Notifications\IqHandoverNotice;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;
use App\Http\Controllers\Auth\IqHumanAuthorizationController;
use App\Http\Controllers\IqSupportUploadController;
use App\Models\GoogleSearchConsoleConnection;
use App\Support\Billing\CommercialStripeBilling;
use App\Support\Billing\ReferralsProLaunchCatalog;
use App\Support\Billing\StripeBillingService;
use App\Support\Inertia\WordPressDirectoryAnalytics;
use App\Services\GoogleSearchConsoleReportService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('iq:inspect-production-persistence', function (ReferralsProLaunchCatalog $catalog): void {
    $this->line(json_encode($catalog->inspectPersistence(), JSON_THROW_ON_ERROR));
})->purpose('Read PostgreSQL persistence fingerprints without changing records.');

Artisan::command('iq:prune-human-authorization', function (): void {
    $now = now()->timestamp;
    DB::table('iq_human_sessions')->where('expires_at', '<=', $now)
        ->where(fn ($query) => $query->whereNull('website_expires_at')
            ->orWhere('website_expires_at', '<=', $now)->orWhereNotNull('revoked_at'))
        ->delete();
    DB::table('iq_sandbox_archive_grants')->where('expires_at', '<=', $now)->delete();
    DB::table('iq_private_update_grants')->where('expires_at', '<=', $now)->delete();
    DB::table('iq_installation_enrollments')->where('deadline', '<=', $now)->delete();
    DB::table('iq_auth_challenges')->where('issued_at', '<=', $now - IqHumanAuthorizationController::DELIVERY_WINDOW)->delete();
    DB::table('iq_auth_accounts')->whereNotExists(function ($query): void {
        $query->from('iq_auth_challenges')->whereColumn('account_digest', 'iq_auth_accounts.digest');
    })->delete();
})->purpose('Remove expired IQ human bootstrap records.');

Schedule::command('iq:prune-human-authorization')->hourly()->withoutOverlapping();

Artisan::command('iq:deliver-website-account-emails', function (DeliverIqWebsiteAccountEmails $delivery, WebsiteSignInGrants $signIn): void {
    $signIn->deliver();
    $delivery->deliver();
})->purpose('Send Foomake sign-in links, welcome emails and website confirmations.');

Schedule::command('iq:deliver-website-account-emails')->everyMinute()->withoutOverlapping();

Artisan::command('iq:collect-wordpress-stats {--scheduled}', function (WordPressDirectoryAnalytics $analytics): int {
    $failures = $analytics->collect($this->option('scheduled') ? 'scheduled' : 'cli');
    foreach ($failures as $failure) {
        $this->warn('Unavailable directory feed for ' . $failure);
    }

    if ($failures === []) {
        $this->info('WordPress.org observations saved.');
    }

    return $failures === [] ? 0 : 1;
})->purpose('Collect public Foomake plugin statistics from WordPress.org.');

Schedule::command('iq:collect-wordpress-stats --scheduled')
    ->everyFiveMinutes()
    ->timezone('UTC')
    ->withoutOverlapping()
    ->when(function (): bool {
        $now = now('UTC');
        $successful = DB::table('iq_wordpress_directory_observations')->where('plugin_slug', '_publisher')
            ->whereIn('kind', ['sync-scheduled', 'sync-github-scheduled', 'sync-ok-scheduled', 'sync-ok-github-scheduled'])
            ->whereJsonLength('payload->failures', 0);
        if ($now->format('H:i') === '04:20') {
            return ! $successful->where('observed_on', $now->toDateString())->exists();
        }

        return $now->format('H') !== '03' && ! $successful->exists()
            && Cache::add('iq-wordpress-directory-bootstrap', true, $now->copy()->addHour());
    });

if (app()->environment(['local', 'testing'])) {
    Schedule::call(IqSupportUploadController::scanQuarantine(...))
        ->name('Scan quarantined IQ test uploads')->everyMinute()->withoutOverlapping();
    Schedule::call(IqSupportUploadController::purgeExpired(...))
        ->name('Prune quarantined IQ test uploads')->everyFiveMinutes()->withoutOverlapping();
}

Artisan::command('billing:reconcile-commercial-grace {agreementId?}', function (
    CommercialStripeBilling $billing,
    ?string $agreementId = null
): int {
    if (! CommercialStripeBilling::enabled()) {
        return 0;
    }
    $now = now()->timestamp;
    $agreements = DB::table('commercial_billing_agreements')->whereNull('renewal_cutoff_canceled_at')
        ->where('cancel_at_period_end', false)->whereNotNull('renewal_failure_invoice_id')->where('paid_through', '<=', $now)
        ->where(fn ($query) => $query->where('renewal_failure_first_at', '<=', $now - 7 * 86400)
            ->orWhere('renewal_failure_period_end', '<=', $now))
        ->when($agreementId !== null, fn ($query) => $query->where('id', $agreementId))->select('id');
    $canceled = $recovered = $pending = $deferred = $errors = 0;
    foreach ($agreements->lazyById() as $agreement) {
        try {
            $result = $billing->reconcileGraceCutoff($agreement->id);
            $canceled += (int) ($result === 'canceled');
            $recovered += (int) ($result === 'recovered');
            $pending += (int) ($result === 'pending');
            $deferred += (int) ($result === 'deferred');
        } catch (\Illuminate\Http\Client\ConnectionException | RuntimeException) {
            $errors++;
        }
    }
    $this->info(sprintf(
        'cutoff reconciliation. Canceled %d, recovered %d, pending %d, deferred %d, errors %d.',
        $canceled,
        $recovered,
        $pending,
        $deferred,
        $errors
    ));

    return (int) ($errors > 0);
})->purpose('Reconcile conclusively unpaid commercial Stripe renewals.');

if (CommercialStripeBilling::enabled()) {
    Schedule::command('billing:reconcile-commercial-grace')->everyFiveMinutes()->withoutOverlapping();
}

Artisan::command('billing:reimburse-commercial-cutoff {invoiceId?}', function (
    CommercialStripeBilling $billing,
    ?string $invoiceId = null
): int {
    if (! CommercialStripeBilling::enabled()) {
        return 0;
    }
    $payments = DB::table('commercial_cutoff_payment_exceptions')->whereIn('disposition', ['unresolved', 'pending'])
        ->when($invoiceId !== null, fn ($query) => $query->where('invoice_id', $invoiceId))->select('invoice_id');
    $counts = ['refunded' => 0, 'pending' => 0, 'review' => 0, 'deferred' => 0, 'ineligible' => 0, 'errors' => 0];
    foreach ($payments->lazyById(column: 'invoice_id') as $payment) {
        try {
            $counts[$billing->reimburseCutoffPayment($payment->invoice_id)]++;
        } catch (\Illuminate\Http\Client\ConnectionException | RuntimeException) {
            $counts['errors']++;
        }
    }
    $this->info(sprintf(
        (CommercialStripeBilling::liveMode() ? 'Live' : 'Sandbox')
            . ' cutoff reimbursements. Refunded %d, pending %d, review %d, deferred %d, skipped %d, errors %d.',
        ...array_values($counts)
    ));

    return (int) ($counts['errors'] > 0);
})->purpose('Reconcile reimbursements of commercial Stripe payments collected after cancellation.');

if (CommercialStripeBilling::enabled()) {
    Schedule::command('billing:reimburse-commercial-cutoff')->everyFiveMinutes()->withoutOverlapping();
}

Artisan::command('billing:reconcile-commercial-changes', function (CommercialStripeBilling $billing): int {
    if (! CommercialStripeBilling::enabled()) {
        return 0;
    }
    $changes = DB::table('iq_billing_changes')->where(function ($query): void {
        $query->where(fn ($pending) => $pending->whereIn('state', ['processing', 'action_required'])
            ->where(fn ($ready) => $ready->whereNotNull('stripe_invoice_id')->orWhereNotNull('stripe_credit_note_attempted_at')
                ->orWhere('expires_at', '>', now()->timestamp)))
            ->orWhere(fn ($scheduled) => $scheduled->where('state', 'scheduled')->where('effective_at', '<=', now()->timestamp));
    })
        ->select('id');
    $failures = 0;
    foreach ($changes->lazyById() as $change) {
        try {
            $billing->advanceBillingChange($change->id);
        } catch (\Illuminate\Http\Client\ConnectionException | RuntimeException) {
            $failures++;
        }
    }
    $this->info(sprintf('commercial change reconciliation. Errors %d.', $failures));

    return (int) ($failures > 0);
})->purpose('Reconcile approved commercial subscription changes with Stripe.');

if (CommercialStripeBilling::enabled()) {
    Schedule::command('billing:reconcile-commercial-changes')->everyMinute()->withoutOverlapping();
}

Artisan::command('billing:remind-commercial-downgrades', function (): int {
    if (! app()->environment(['local', 'testing'])) {
        return 0;
    }
    $now = now()->timestamp;
    $rows = DB::table('iq_billing_changes')->where('state', 'scheduled')->where('effective_at', '>', $now)
        ->where('effective_at', '<=', $now + 7 * 86400)->where('downgrade_reminder_stage', '<', 2)->select('id');
    foreach ($rows->lazyById() as $candidate) {
        DB::transaction(function () use ($candidate, $now): void {
            $query = DB::table('iq_billing_changes')->where('id', $candidate->id)->where('state', 'scheduled');
            $change = $query->lockForUpdate()->first();
            if (! $change || (int) $change->effective_at <= $now) {
                return;
            }
            $stage = (int) $change->effective_at <= $now + 86400 ? 2 : 1;
            if ((int) $change->downgrade_reminder_stage >= $stage) {
                return;
            }
            $recipient = User::find($change->user_id);
            $reminder = new IqDowngradeReminder($change->id);
            if (! $recipient || ! $reminder->shouldSend($recipient, 'mail')) {
                return;
            }
            $query->update(['downgrade_reminder_stage' => $stage]);
            $recipient->notify($reminder);
        }, 3);
    }

    return 0;
})->purpose('Queue advance notices for scheduled commercial production seat reductions.');

if (app()->environment(['local', 'testing'])) {
    Schedule::command('billing:remind-commercial-downgrades')->hourly()->withoutOverlapping();
}

Artisan::command('iq:notify-expired-handovers', function (): int {
    if (! app()->environment(['local', 'testing'])) {
        return 0;
    }
    $now = now()->timestamp;
    $pending = DB::table('iq_client_handovers')->whereNull('paid_at')->whereNull('expiration_queued_at')
        ->where('expires_at', '<=', $now)->select('id');
    foreach ($pending->lazyById() as $candidate) {
        DB::transaction(function () use ($candidate, $now): void {
            $query = DB::table('iq_client_handovers')->where('id', $candidate->id)->whereNull('paid_at')
                ->whereNull('expiration_queued_at')->where('expires_at', '<=', $now);
            if ($row = $query->lockForUpdate()->first()) {
                $query->update(['expiration_queued_at' => $now]);
                Notification::route('mail', Crypt::decryptString($row->recipient_email))
                    ->notify(new IqHandoverNotice($row->id, 'expired'));
            }
        }, 3);
    }

    return 0;
})->purpose('Queue expiration notices for unpaid IQ client transitions.');

if (app()->environment(['local', 'testing'])) {
    Schedule::command('iq:notify-expired-handovers')->everyFiveMinutes()->withoutOverlapping();
}

Artisan::command('billing:sync-stripe {tenantId?}', function (StripeBillingService $billing, ?string $tenantId = null): int {
    $query = Tenant::query()
        ->where('billing_provider', 'stripe')
        ->whereNotNull('billing_provider_subscription_id');

    if ($tenantId !== null) {
        $query->whereKey($tenantId);
    }

    $synced = 0;

    foreach ($query->cursor() as $tenant) {
        try {
            if ($billing->syncSubscription((string) $tenant->billing_provider_subscription_id)) {
                $synced++;
            }
        } catch (\Throwable $exception) {
            $this->warn(sprintf(
                'Tenant %d could not be synchronized: %s',
                $tenant->id,
                $exception->getMessage()
            ));
        }
    }

    $this->info(sprintf('Synced %d tenant(s).', $synced));

    return 0;
})->purpose('Synchronize tenant billing state with Stripe.');

Artisan::command('search-console:report {--path=search_console_report.md}', function (
    GoogleSearchConsoleReportService $reports
): int {
    $query = GoogleSearchConsoleConnection::query()
        ->where('status', GoogleSearchConsoleConnection::STATUS_CONNECTED)
        ->whereNotNull('refresh_token');

    $siteUrl = config('services.google_search_console.site_url');

    if (is_string($siteUrl) && $siteUrl !== '') {
        $query->where('site_url', $siteUrl);
    }

    $connections = $query->get();

    if ($connections->isEmpty()) {
        $this->error('No connected FooMake Google Search Console connection found.');

        return 1;
    }

    if ($connections->count() > 1) {
        $this->error('Multiple Google Search Console connections found. Configure GOOGLE_SEARCH_CONSOLE_SITE_URL.');

        return 1;
    }

    $path = (string) $this->option('path');
    $targetPath = str_starts_with($path, DIRECTORY_SEPARATOR)
        ? $path
        : base_path($path);
    $targetDirectory = dirname($targetPath);

    if (! File::isDirectory($targetDirectory)) {
        $this->error('Report directory does not exist: ' . $targetDirectory);

        return 1;
    }

    /** @var GoogleSearchConsoleConnection $connection */
    $connection = $connections->first();

    File::put($targetPath, $reports->markdown($connection, now()));

    $this->info('Search Console report written to ' . $targetPath);

    return 0;
})->purpose('Write a Google Search Console markdown report with analysis and recommendations.');
