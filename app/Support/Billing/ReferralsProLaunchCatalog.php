<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Http\Controllers\IqPublisherReleaseController;
use App\Http\Controllers\IqPublisherTrustController;
use App\Support\Inertia\WordPressDirectoryAnalytics;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use DomainException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Prepare the approved Referrals Pro schedule on the existing Stripe seller.
 */
final class ReferralsProLaunchCatalog
{
    public const MAXIMUM_SELF_SERVE_SITES = 24;

    private const TABLE = 'iq_referrals_launch_catalog';
    private const PRODUCT = 'prod_foomake_referrals_pro';
    private const PURPOSE = 'foomake_referrals_pro';
    private const PERSISTENCE_MARKER = '_production_persistence_20261222';
    private const WEBHOOK_URL = 'https://foomake.com/billing/stripe/webhook';
    private const COMMERCIAL_WEBHOOK_URL = 'https://foomake.com/billing/stripe/referrals-webhook';
    private const WEBHOOK_EVENTS = ['invoice.payment_succeeded', 'invoice.payment_failed', 'checkout.session.completed',
        'checkout.session.expired', 'customer.subscription.updated', 'customer.subscription.deleted'];

    /** Resolve the checked-in price schedule in integer minor units. */
    public function manifest(): array
    {
        $manifest = json_decode($this->source(), true, flags: JSON_THROW_ON_ERROR);
        if (($manifest['maximum_sites'] ?? null) !== self::MAXIMUM_SELF_SERVE_SITES) {
            throw new DomainException('The launch price book and self-service quantity limit disagree.');
        }

        return $manifest;
    }

    /** Summarize the approved price book and account binding for the verified publisher. */
    public function overview(): array
    {
        $manifest = $this->manifest();
        $row = $this->record($manifest);

        return [
            ...$manifest,
            'foundingEnrollment' => (bool) $row->founding_enrollment,
            'foundingChangedAt' => $row->founding_changed_at,
            'seller' => $row->seller_name,
            'sellerId' => $row->seller_id,
            'verifiedAt' => $row->verified_at,
            'preparedAt' => $row->prepared_at,
            'stripeProduct' => $row->stripe_product_id,
            'stripePrices' => json_decode($row->stripe_prices ?? '{}', true, flags: JSON_THROW_ON_ERROR),
            'salesEnabled' => CommercialStripeBilling::liveSalesEnabled(),
        ];
    }

    /** Compare effective PostgreSQL routes without sending credentials or database identifiers. */
    public function inspectPersistence(bool $mark = false): array
    {
        $connection = DB::connection();
        $key = (string) config('app.key');
        if ($connection->getDriverName() !== 'pgsql' || $key === '') {
            throw new DomainException('The persistence probe requires PostgreSQL and the application key.');
        }
        $inserted = null;
        if ($mark) {
            if ($connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
                throw new DomainException('The persistence marker requires a committed write.');
            }
            $inserted = $connection->table('iq_wordpress_directory_observations')->insertOrIgnore([
                'plugin_slug' => self::PERSISTENCE_MARKER,
                'kind' => 'persistence-probe',
                'observed_on' => '2026-12-22',
                'payload' => '{}',
                'collected_at' => now('UTC'),
            ]) === 1;
        }
        $fingerprint = static fn (string $label, array $value): string => substr(hash_hmac(
            'sha256', 'fm-persistence:' . $label . ':' . json_encode($value, JSON_THROW_ON_ERROR), $key
        ), 0, 20);
        $sql = <<<'SQL'
            SELECT current_database() AS database_name, current_user AS database_user,
                   current_schema() AS schema_name, current_setting('search_path') AS search_path,
                   inet_server_addr()::text AS server_address, current_setting('port') AS server_port,
                   pg_postmaster_start_time()::text AS postmaster_started,
                   (SELECT oid::text FROM pg_database WHERE datname = current_database()) AS database_oid,
                   to_regclass('iq_referrals_launch_catalog')::oid::text AS catalog_oid,
                   to_regclass('iq_wordpress_directory_observations')::oid::text AS directory_oid,
                   CASE WHEN has_function_privilege('pg_catalog.pg_control_system()', 'EXECUTE')
                        THEN (SELECT system_identifier::text FROM pg_catalog.pg_control_system()) END AS cluster_id,
                   pg_is_in_recovery()::int AS in_recovery,
                   current_setting('transaction_read_only') AS read_only,
                   (SELECT (seller_id IS NOT NULL)::int FROM iq_referrals_launch_catalog
                     WHERE revision = 'referrals-pro-launch-v1') AS seller_bound,
                   (SELECT (SELECT count(*) FROM json_object_keys(COALESCE(stripe_prices::json, '{}'::json)))
                      FROM iq_referrals_launch_catalog WHERE revision = 'referrals-pro-launch-v1') AS price_count,
                   (SELECT verified_at FROM iq_referrals_launch_catalog
                     WHERE revision = 'referrals-pro-launch-v1') AS catalog_verified_at,
                   (SELECT max(collected_at) FROM iq_wordpress_directory_observations
                     WHERE plugin_slug = '_publisher' AND kind LIKE 'sync-ok-%') AS directory_success_at,
                   (SELECT max(collected_at) FROM iq_wordpress_directory_observations
                     WHERE plugin_slug = '_publisher' AND kind IN ('sync-ok-scheduled', 'sync-ok-github-scheduled')) AS directory_scheduled_at,
                   (SELECT max(observed_on) FROM iq_wordpress_directory_observations
                     WHERE plugin_slug = 'foomake-referrals' AND kind = 'downloads') AS latest_download_day,
                   (SELECT max(observed_on) FROM iq_wordpress_directory_observations
                     WHERE plugin_slug = 'foomake-referrals' AND kind = 'search') AS latest_keyword_day,
                   (SELECT collected_at FROM iq_wordpress_directory_observations
                     WHERE plugin_slug = :marker AND kind = 'persistence-probe' AND observed_on = DATE '2026-12-22') AS marker_at
            SQL;
        $routes = [];
        foreach (['read' => $connection->getReadPdo(), 'write' => $connection->getPdo()] as $kind => $pdo) {
            $statement = $pdo->prepare($sql);
            $statement->execute(['marker' => self::PERSISTENCE_MARKER]);
            $row = $statement->fetch(\PDO::FETCH_ASSOC);
            if (! is_array($row)) {
                throw new DomainException('PostgreSQL did not return its persistence state.');
            }
            $routes[$kind] = [
                'database' => $fingerprint('database', [$row['database_name'], $row['database_oid'], $row['schema_name'], $row['search_path']]),
                'database_role' => $fingerprint('role', [$row['database_user']]),
                'server' => $fingerprint('server', [$row['server_address'], $row['server_port'], $row['postmaster_started']]),
                'cluster' => $row['cluster_id'] === null ? null : $fingerprint('cluster', [$row['cluster_id']]),
                'relations' => $fingerprint('relations', [$row['catalog_oid'], $row['directory_oid']]),
                'in_recovery' => (bool) $row['in_recovery'],
                'read_only' => $row['read_only'] === 'on',
                'seller_bound' => (bool) $row['seller_bound'],
                'price_count' => (int) $row['price_count'],
                'catalog_verified_at' => $row['catalog_verified_at'],
                'directory_success_at' => $row['directory_success_at'],
                'directory_scheduled_at' => $row['directory_scheduled_at'],
                'latest_download_day' => $row['latest_download_day'],
                'latest_keyword_day' => $row['latest_keyword_day'],
                'marker_at' => $row['marker_at'],
            ];
        }
        $queue = (string) config('queue.default');
        $queueConfig = (array) config('queue.connections.' . $queue, []);
        $targets = ['driver', 'host', 'port', 'database', 'search_path'];

        return [
            'observed_at' => now('UTC')->toIso8601String(),
            'runtime' => app()->runningInConsole() ? 'console' : 'http',
            'app_key_tag' => $fingerprint('key', []),
            'app_node' => $fingerprint('node', [gethostname()]),
            'release_path' => $fingerprint('release', [realpath(base_path())]),
            'cached_configuration' => app()->configurationIsCached(),
            'configured_database' => $fingerprint('configuration', [
                array_map($connection->getConfig(...), $targets),
                array_intersect_key((array) $connection->getConfig('read'), array_flip($targets)),
                array_intersect_key((array) $connection->getConfig('write'), array_flip($targets)),
            ]),
            'configured_database_url' => filled(config('database.connections.' . $connection->getName() . '.url')),
            'queue_driver' => $queueConfig['driver'] ?? null,
            'queue_database' => ($queueConfig['driver'] ?? null) === 'database'
                ? ($queueConfig['connection'] ?? $connection->getName()) === $connection->getName() : null,
            'transaction_depth' => $connection->transactionLevel(),
            'marker_inserted' => $inserted,
            'routes' => $routes,
        ];
    }

    /** Probe the live purchase prerequisites without creating provider objects or returning secrets. */
    public function inspectReadiness(): array
    {
        $stripe = $this->stripe();
        $seller = $this->verifiedSeller($stripe);
        $row = $this->record($this->manifest());
        if ($row->seller_id !== null && $row->seller_id !== $seller['id']) {
            throw new DomainException('The production seller does not match the prepared catalog.');
        }
        $hooks = $stripe->get('webhook_endpoints', ['limit' => 100]);
        $hookStatus = $hooks->successful() ? 'events_missing' : 'unavailable';
        $enabledHooks = $this->matchingWebhookEndpoints((array) $hooks->json('data'));
        foreach ($enabledHooks as $hook) {
            $events = $hook['enabled_events'] ?? [];
            if (in_array('*', $events, true) || array_diff(self::WEBHOOK_EVENTS, $events) === []) {
                $hookStatus = 'configured';
                break;
            }
        }
        try {
            IqPublisherReleaseController::privateDisk();
            $privateVolume = true;
        } catch (HttpExceptionInterface) {
            $privateVolume = false;
        }
        $trust = app(IqPublisherTrustController::class);
        $database = DB::connection();
        $driver = $database->getDriverName();
        $path = $driver === 'sqlite' ? realpath($database->getDatabaseName()) : false;
        $appPath = realpath(base_path());
        $deployments = $appPath && basename(dirname($appPath)) === 'releases' ? dirname($appPath) : $appPath;
        $directory = app(WordPressDirectoryAnalytics::class)->synchronizationStatus();
        $portals = $this->portalRegistry($stripe);
        $nonDefault = array_values(array_filter($portals ?? [], static fn (array $portal): bool => ($portal['is_default'] ?? null) !== true));
        $portal = count($nonDefault) === 1 ? $nonDefault[0] : (count($portals ?? []) === 1 ? $portals[0] : null);
        $portalValid = count($nonDefault) === 1 && $this->matchesPortal($nonDefault[0]);
        $commercialHook = collect((array) $hooks->json('data'))->first(fn (array $hook): bool =>
            $this->matchesCommercialWebhook($hook, (string) $row->stripe_webhook_endpoint_id));

        return [
            'seller_account_suffix' => substr($seller['id'], -6),
            'seller_binding' => $row->seller_id === null ? 'absent' : 'matching',
            'stored_price_mappings' => count(json_decode($row->stripe_prices ?? '{}', true, flags: JSON_THROW_ON_ERROR)),
            'database_driver' => $driver,
            'sqlite_inside_deployment' => $driver === 'sqlite' && $path && $deployments
                ? str_starts_with($path, $deployments . DIRECTORY_SEPARATOR) : null,
            'directory_latest_success' => $directory['successful']['at'] ?? null,
            'directory_latest_scheduled' => $directory['scheduled']['at'] ?? null,
            'stripe_webhook_events' => $hookStatus,
            'stripe_matching_webhook_endpoints' => $hooks->successful() ? count($enabledHooks) : null,
            'webhook_signing_configured' => filled(config('services.stripe.webhook_secret')),
            'commercial_webhook_configured' => $commercialHook !== null && $this->commercialWebhookSecret() !== null,
            'commercial_portal_configured' => $portalValid,
            'portal_registry_count' => $portals === null ? null : count($portals),
            'portal_is_default' => $portal['is_default'] ?? null,
            'portal_login_enabled' => data_get($portal, 'login_page.enabled'),
            'portal_updates_enabled' => data_get($portal, 'features.subscription_update.enabled'),
            'portal_invoice_history_enabled' => data_get($portal, 'features.invoice_history.enabled'),
            'portal_payment_method_update_enabled' => data_get($portal, 'features.payment_method_update.enabled'),
            'portal_cancellation_enabled' => data_get($portal, 'features.subscription_cancel.enabled'),
            'portal_cancellation_mode' => data_get($portal, 'features.subscription_cancel.mode'),
            'portal_cancellation_proration' => data_get($portal, 'features.subscription_cancel.proration_behavior'),
            'private_volume_accessible' => $privateVolume,
            'private_volume_root_configured' => filled(config('filesystems.disks.commercial-private.root')),
            'entitlement_signer_configured' => $trust->productionKey('entitlement') !== null,
            'release_signer_configured' => $trust->productionKey('release') !== null,
            'production_signer_settings_present' => [
                'entitlement_root' => filled(config('services.iq.publisher_roots.entitlement')),
                'release_root' => filled(config('services.iq.publisher_roots.release')),
                'entitlement_socket' => filled(config('services.iq.production_signers.entitlement.socket')),
                'release_socket' => filled(config('services.iq.production_signers.release.socket')),
                'entitlement_public_key' => filled(config('services.iq.production_signers.entitlement.public_key')),
                'release_public_key' => filled(config('services.iq.production_signers.release.public_key')),
            ],
            'private_candidates' => DB::table('iq_publisher_releases')->where('product_id', 'foomake-referrals')
                ->where('status', 'candidate')->count(),
            'approved_stable' => IqPublisherReleaseController::approvedStable(),
            'live_billing' => CommercialStripeBilling::liveMode(),
            'sales_enabled' => CommercialStripeBilling::liveSalesEnabled(),
        ];
    }

    /** Prepare billing settings without opening a Checkout or changing MRP settings. */
    public function prepareBilling(): array
    {
        $stripe = $this->stripe();
        $seller = $this->verifiedSeller($stripe);
        if ($this->record($this->manifest())->seller_id !== $seller['id']) {
            throw new DomainException('Verify and bind the existing seller before changing its settings.');
        }
        $webhookStatus = $this->prepareWebhookEvents($stripe);
        $portalStatus = $this->preparePortal($stripe);

        return [
            'seller_account_suffix' => substr($seller['id'], -6),
            'commercial_portal_configured' => $portalStatus === 'configured',
            'portal_status' => $portalStatus,
            'stripe_webhook_events' => $webhookStatus,
            'sales_enabled' => CommercialStripeBilling::liveSalesEnabled(),
        ];
    }

    /** Register one commercial endpoint on the existing seller without changing the MRP webhook. */
    public function prepareCommercialWebhook(): array
    {
        $lock = Cache::lock('iq-referrals-live-webhook', 90);
        if (! $lock->get()) {
            throw new DomainException('Commercial webhook configuration is already running.');
        }
        try {
            $manifest = $this->manifest();
            $row = $this->record($manifest);
            $stripe = $this->stripe();
            $seller = $this->verifiedSeller($stripe);
            if ($row->seller_id !== $seller['id'] || $row->prepared_at === null) {
                throw new DomainException('Verify the approved Stripe seller and Price mappings first.');
            }
            $listing = $stripe->get('webhook_endpoints', ['limit' => 100]);
            if (! $listing->successful() || $listing->json('has_more') !== false || ! is_array($listing->json('data'))) {
                throw new DomainException('Stripe did not return a complete live webhook inventory.');
            }
            $existing = array_values(array_filter($listing->json('data'), static fn (array $hook): bool =>
                ($hook['url'] ?? null) === self::COMMERCIAL_WEBHOOK_URL));
            if (count($existing) === 1 && $this->matchesCommercialWebhook($existing[0], (string) $row->stripe_webhook_endpoint_id)
                && $this->commercialWebhookSecret() !== null) {
                return ['commercial_webhook_configured' => true, 'created' => false];
            }
            if ($existing !== [] || $row->stripe_webhook_endpoint_id !== null || $row->encrypted_stripe_webhook_secret !== null) {
                throw new DomainException('The existing commercial webhook and its binding require reconciliation.');
            }
            if (blank(config('app.key'))) {
                throw new DomainException('The application encryption key is unavailable.');
            }
            $created = $stripe->withHeader('Idempotency-Key', 'foomake-referrals-commercial-webhook-v1')
                ->post('webhook_endpoints', [
                    'url' => self::COMMERCIAL_WEBHOOK_URL,
                    'enabled_events' => self::WEBHOOK_EVENTS,
                    'metadata' => ['foomake_catalog' => self::PURPOSE],
                    'description' => 'Foomake Referrals Pro commercial billing',
                ]);
            $id = $created->json('id');
            $secret = $created->json('secret');
            if (! $created->successful() || ! is_string($id) || ! $this->matchesCommercialWebhook((array) $created->json(), $id)
                || ! is_string($secret) || ! preg_match('/^whsec_[A-Za-z0-9]{16,128}$/D', $secret)) {
                throw new DomainException('Stripe did not verify the new commercial webhook endpoint.');
            }
            $updated = DB::table(self::TABLE)->where('revision', $manifest['revision'])->where('seller_id', $seller['id'])
                ->whereNull('stripe_webhook_endpoint_id')->whereNull('encrypted_stripe_webhook_secret')->update([
                    'stripe_webhook_endpoint_id' => $id,
                    'encrypted_stripe_webhook_secret' => Crypt::encryptString($secret),
                ]);
            if ($updated !== 1 || $this->commercialWebhookSecret() === null) {
                throw new DomainException('The commercial webhook binding was not preserved.');
            }

            return ['commercial_webhook_configured' => true, 'created' => true];
        } finally {
            $lock->release();
        }
    }

    /** Read the endpoint credential only inside the publisher runtime. */
    public function commercialWebhookSecret(): ?string
    {
        $row = $this->record($this->manifest());
        if ($row->stripe_webhook_endpoint_id === null || $row->encrypted_stripe_webhook_secret === null) {
            return null;
        }
        try {
            $secret = Crypt::decryptString($row->encrypted_stripe_webhook_secret);
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            return null;
        }

        return preg_match('/^whsec_[A-Za-z0-9]{16,128}$/D', $secret) ? $secret : null;
    }

    /** Check that Stripe assigned only the intended endpoint, purpose, and live event inventory. */
    private function matchesCommercialWebhook(array $hook, string $id): bool
    {
        return preg_match('/^we_[A-Za-z0-9]+$/D', $id) && ($hook['id'] ?? null) === $id
            && ($hook['url'] ?? null) === self::COMMERCIAL_WEBHOOK_URL && ($hook['livemode'] ?? null) === true
            && ($hook['status'] ?? null) === 'enabled' && data_get($hook, 'metadata.foomake_catalog') === self::PURPOSE
            && is_array($hook['enabled_events'] ?? null)
            && array_diff(self::WEBHOOK_EVENTS, $hook['enabled_events']) === []
            && array_diff($hook['enabled_events'], self::WEBHOOK_EVENTS) === [];
    }

    /** Remove Referrals cancellation behavior if Stripe assigned its portal as the account default. */
    public function protectDefaultPortal(): array
    {
        $stripe = $this->stripe();
        $seller = $this->verifiedSeller($stripe);
        $row = $this->record($this->manifest());
        $portals = array_values(array_filter($this->portalRegistry($stripe) ?? [],
            static fn (array $portal): bool => ($portal['is_default'] ?? null) === true));
        $portal = count($portals) === 1 ? $portals[0] : null;
        $id = $portal['id'] ?? null;
        if (($row->seller_id !== null && $row->seller_id !== $seller['id']) || ! is_string($id)
            || ! preg_match('/^bpc_[A-Za-z0-9]+$/D', $id) || ($portal['livemode'] ?? null) !== true
            || ($portal['is_default'] ?? null) !== true) {
            throw new DomainException('The Referrals configuration is not the uniquely verified account default.');
        }
        if (data_get($portal, 'features.subscription_cancel.enabled') !== false) {
            $updated = $stripe->post('billing_portal/configurations/' . $id, [
                'features' => ['subscription_cancel' => ['enabled' => 'false']],
            ]);
            if (! $updated->successful() || $updated->json('id') !== $id || $updated->json('is_default') !== true
                || $updated->json('features.subscription_cancel.enabled') !== false
                || $updated->json('features.payment_method_update.enabled') !== data_get($portal, 'features.payment_method_update.enabled')
                || $updated->json('features.invoice_history.enabled') !== data_get($portal, 'features.invoice_history.enabled')
                || $updated->json('features.subscription_update.enabled') !== data_get($portal, 'features.subscription_update.enabled')) {
                throw new DomainException('Stripe did not verify the default portal mitigation.');
            }
        }

        return ['seller_account_suffix' => substr($seller['id'], -6), 'default_portal_cancellation_enabled' => false];
    }

    /** Keep the account's pre-existing default configuration reserved for its existing consumers. */
    private function preparePortal(PendingRequest $stripe): string
    {
        try {
            $portal = $this->preparedPortal($stripe, requireVerifiedLookup: true);
        } catch (DomainException) {
            return 'portal_lookup_unverified';
        }
        if ($portal !== null) {
            return 'configured';
        }
        $default = $stripe->get('billing_portal/configurations', ['active' => 'true', 'is_default' => 'true', 'limit' => 2]);
        if (! $default->successful() || $default->json('has_more') !== false
            || count((array) $default->json('data')) !== 1 || $default->json('data.0.is_default') !== true
            || $default->json('data.0.livemode') !== true) {
            return 'existing_default_unverified';
        }
        $created = (clone $stripe)->withHeader('Idempotency-Key', 'foomake-referrals-pro-portal-v2')
                ->post('billing_portal/configurations', [
                    'business_profile' => ['headline' => 'Foomake Referrals Pro'],
                    'metadata' => ['foomake_catalog' => self::PURPOSE],
                    'login_page' => ['enabled' => 'false'],
                    'features' => [
                        'payment_method_update' => ['enabled' => 'true'], 'invoice_history' => ['enabled' => 'true'],
                        'subscription_update' => ['enabled' => 'false'],
                        'subscription_cancel' => ['enabled' => 'true', 'mode' => 'at_period_end', 'proration_behavior' => 'none'],
                    ],
                ]);
        if (! $created->successful()) {
            $code = (string) $created->json('error.code');

            return preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $code) ? $code : 'stripe_rejected_portal_configuration';
        }

        return $this->matchesPortal((array) $created->json()) ? 'configured' : 'created_portal_properties_unverified';
    }

    /** Resolve the provisioned configuration without storing a provider identifier in every deployment. */
    public function livePortalId(): ?string
    {
        return $this->preparedPortal($this->stripe());
    }

    /** Reuse only the explicitly marked, non-default live Customer Portal. */
    private function preparedPortal(PendingRequest $stripe, bool $requireVerifiedLookup = false): ?string
    {
        $portals = $this->portalRegistry($stripe);
        if ($portals === null) {
            if ($requireVerifiedLookup) {
                throw new DomainException('Stripe did not return a complete commercial portal lookup.');
            }

            return null;
        }
        $portals = array_values(array_filter($portals, static fn (array $portal): bool => ($portal['is_default'] ?? null) !== true));
        if ($portals === []) {
            return null;
        }
        if (count($portals) !== 1 || ! $this->matchesPortal($portals[0])) {
            throw new DomainException('The designated commercial portal has conflicting settings.');
        }

        return $portals[0]['id'];
    }

    /** Read the account's portal inventory without exposing IDs, URLs or credentials. */
    private function portalRegistry(PendingRequest $stripe): ?array
    {
        $response = $stripe->get('billing_portal/configurations', ['active' => 'true', 'limit' => 100]);
        if (! $response->successful() || $response->json('has_more') !== false || ! is_array($response->json('data'))) {
            return null;
        }

        return array_values(array_filter($response->json('data'), static fn (array $portal): bool =>
            data_get($portal, 'metadata.foomake_catalog') === self::PURPOSE));
    }

    /** Confirm the portal supports payment recovery and paid-through cancellation only. */
    private function matchesPortal(array $portal): bool
    {
        return preg_match('/^bpc_[A-Za-z0-9]+$/D', (string) ($portal['id'] ?? ''))
            && ($portal['livemode'] ?? null) === true && ($portal['active'] ?? null) === true && ($portal['is_default'] ?? null) === false
            && data_get($portal, 'metadata.foomake_catalog') === self::PURPOSE
            && data_get($portal, 'login_page.enabled') === false
            && data_get($portal, 'features.subscription_update.enabled') === false
            && data_get($portal, 'features.subscription_cancel.enabled') === true
            && data_get($portal, 'features.subscription_cancel.mode') === 'at_period_end'
            && data_get($portal, 'features.subscription_cancel.proration_behavior') === 'none'
            && data_get($portal, 'features.payment_method_update.enabled') === true
            && data_get($portal, 'features.invoice_history.enabled') === true;
    }

    /** Keep the existing webhook address and secret and extend only its event allowlist. */
    private function prepareWebhookEvents(PendingRequest $stripe): string
    {
        $list = $stripe->get('webhook_endpoints', ['limit' => 100]);
        if (! $list->successful() || $list->json('has_more') !== false || ! filled(config('services.stripe.webhook_secret'))) {
            return 'existing_endpoint_unverified';
        }
        $matches = $this->matchingWebhookEndpoints((array) $list->json('data'));
        $id = $matches[0]['id'] ?? '';
        $events = $matches[0]['enabled_events'] ?? null;
        if (count($matches) !== 1 || ! preg_match('/^we_[A-Za-z0-9]+$/D', $id) || ! is_array($events)) {
            return 'existing_endpoint_unverified';
        }
        if (in_array('*', $events, true) || array_diff(self::WEBHOOK_EVENTS, $events) === []) {
            return 'configured';
        }
        $desired = array_values(array_unique([...$events, ...self::WEBHOOK_EVENTS]));
        $response = $stripe->post('webhook_endpoints/' . $id, ['enabled_events' => $desired]);

        return $response->successful() && $response->json('id') === $id && $response->json('url') === self::WEBHOOK_URL
            && $response->json('livemode') === true && $response->json('status') === 'enabled'
            && array_diff($desired, (array) $response->json('enabled_events')) === [] ? 'configured' : 'update_unverified';
    }

    /** Identify enabled live endpoints for the current canonical application URL. */
    private function matchingWebhookEndpoints(array $endpoints): array
    {
        return array_values(array_filter($endpoints, static fn (array $hook): bool =>
            ($hook['url'] ?? null) === self::WEBHOOK_URL && ($hook['livemode'] ?? null) === true && ($hook['status'] ?? null) === 'enabled'));
    }

    /** Read the current offer, taking the enrollment writer's lock during authorization. */
    public function enrollmentSchedule(bool $lock = false): string
    {
        $row = $this->record($this->manifest(), $lock);

        return $row->founding_enrollment ? 'founding' : 'regular';
    }

    /** Accept a quoted offer once while its enrollment policy still matches. */
    public function authorizeCheckout(object $quote, int $now): bool
    {
        if ($quote->checkout_authorized_at !== null || $quote->checkout_closed_at !== null
            || (int) $quote->expires_at <= $now || $quote->price_schedule !== $this->enrollmentSchedule(lock: true)) {
            return false;
        }
        $updated = DB::table('iq_checkout_quotes')->where('id', $quote->id)->whereNull('checkout_authorized_at')
            ->whereNull('checkout_closed_at')->update(['checkout_authorized_at' => $now]);
        if ($updated === 1) {
            $quote->checkout_authorized_at = $now;
        }

        return $updated === 1;
    }

    /** Resolve exact approved volume prices using only the verified immutable mapping. */
    public function priceTiers(string $currency, string $interval, string $schedule): array
    {
        if (! in_array($currency, ['cad', 'usd'], true) || ! in_array($interval, ['month', 'year'], true)
            || ! in_array($schedule, ['founding', 'regular'], true)) {
            throw new DomainException('The requested launch price schedule is unavailable.');
        }
        $manifest = $this->manifest();
        $row = $this->record($manifest);
        $prices = json_decode($row->stripe_prices ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $price = $prices[$currency . '_' . $schedule . '_' . $interval] ?? null;
        if ($row->prepared_at === null || ! is_string($price) || ! preg_match('/^price_[A-Za-z0-9]+$/D', $price)) {
            throw new DomainException('The requested launch price has no verified provider reference.');
        }
        $code = strtoupper($currency);

        return array_map(static fn (array $tier): array => [
            'currency' => $code, 'interval' => $interval, 'minimum_sites' => $tier['minimum'],
            'maximum_sites' => $tier['maximum'], 'unit_amount' => $tier[$code][$schedule][$interval],
            'price_version' => $price,
        ], $manifest['tiers']);
    }

    /** Record enrollment policy without changing subscriptions or publishing an offer. */
    public function setFoundingEnrollment(bool $open, int $actor): void
    {
        $manifest = $this->manifest();
        $this->record($manifest);

        DB::table(self::TABLE)->where('revision', $manifest['revision'])->where('founding_enrollment', '!=', $open)->update([
            'founding_enrollment' => $open,
            'founding_changed_by' => $actor,
            'founding_changed_at' => now('UTC'),
        ]);
    }

    /** Verify the existing seller or create only inactive products and prices. */
    public function prepare(bool $provision): array
    {
        $lock = Cache::lock('iq-referrals-launch-stripe-catalog', 180);
        if (! $lock->get()) {
            throw new DomainException('Another Stripe catalog check is running.');
        }

        try {
            $manifest = $this->manifest();
            $row = $this->record($manifest);
            if ($provision && $row->verified_at === null) {
                throw new DomainException('Verify the existing Stripe seller before preparing prices.');
            }
            $stripe = $this->stripe();
            $account = $this->verifiedSeller($stripe);
            if ($row->seller_id !== null && $row->seller_id !== $account['id']) {
                throw new DomainException('The Stripe account differs from the previously verified seller.');
            }
            $query = DB::table(self::TABLE)->where('revision', $manifest['revision']);
            $query->update([
                'seller_id' => $account['id'],
                'seller_name' => $account['name'],
                'seller_charges_enabled' => $account['charges_enabled'],
                'verified_at' => now('UTC'),
            ]);
            $mapped = json_decode($row->stripe_prices ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            if ($provision) {
                $this->prepareProduct($stripe, $manifest['revision']);
                $query->update(['stripe_product_id' => self::PRODUCT]);
                $mapped = $this->preparePrices($stripe, $manifest, $mapped);
                $query->update([
                    'stripe_prices' => json_encode($mapped, JSON_THROW_ON_ERROR),
                    'prepared_at' => $row->prepared_at ?? now('UTC'),
                ]);
            }

            return [
                'catalog_revision' => $manifest['revision'],
                'seller_account_suffix' => substr($account['id'], -6),
                'seller_charges_enabled' => $account['charges_enabled'],
                'price_schedules' => count($mapped),
                'catalog_prepared' => $provision || $row->prepared_at !== null,
                'sales_enabled' => false,
            ];
        } finally {
            $lock->release();
        }
    }

    /** Reattach only existing, independently verified Stripe objects to the approved schedule. */
    public function recoverMappings(bool $apply): array
    {
        $manifest = $this->manifest();
        $this->record($manifest);
        $stripe = $this->stripe();
        $seller = $this->verifiedSeller($stripe);
        $this->prepareProduct($stripe, $manifest['revision'], allowCreate: false);
        $verified = $this->preparePrices($stripe, $manifest, [], allowCreate: false);

        return DB::transaction(function () use ($manifest, $seller, $verified, $apply): array {
            $row = $this->record($manifest, $apply);
            if (($row->seller_id !== null && $row->seller_id !== $seller['id'])
                || ($row->stripe_product_id !== null && $row->stripe_product_id !== self::PRODUCT)) {
                throw new DomainException('The existing catalog is already bound to a different Stripe seller or product.');
            }
            $existing = json_decode($row->stripe_prices ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($existing)) {
                throw new DomainException('The existing catalog Price bindings are invalid.');
            }
            foreach ($verified as $key => $id) {
                if (array_key_exists($key, $existing) && $existing[$key] !== $id) {
                    throw new DomainException('An existing Stripe Price binding differs from the verified reference.');
                }
            }
            $new = array_diff_key($verified, $existing);
            $changes = array_filter([
                'seller_id' => $seller['id'], 'seller_name' => $seller['name'],
                'seller_charges_enabled' => $seller['charges_enabled'], 'verified_at' => now('UTC'),
                'stripe_product_id' => self::PRODUCT, 'prepared_at' => now('UTC'),
            ], static fn ($value, $column): bool => $row->{$column} === null, ARRAY_FILTER_USE_BOTH);
            if ($new !== []) {
                $changes['stripe_prices'] = json_encode($existing + $new, JSON_THROW_ON_ERROR);
            }
            if ($apply && $changes !== []) {
                DB::table(self::TABLE)->where('revision', $manifest['revision'])->update($changes);
            }

            return [
                'seller_account_suffix' => substr($seller['id'], -6),
                'verified_prices' => count($verified), 'missing_price_mappings' => count($new),
                'catalog_write' => $apply && $changes !== [],
            ];
        }, 3);
    }

    /** Reuse the production integration while verifying its actual MRP seller anchor. */
    private function stripe(): PendingRequest
    {
        $key = (string) config('services.stripe.secret');
        if (! app()->environment('production') || ! preg_match('/^(?:sk|rk)_live_/', $key)) {
            throw new DomainException('The existing production Stripe credential is unavailable.');
        }

        return Http::baseUrl('https://api.stripe.com/v1/')->withToken($key)->asForm()
            ->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(8);
    }

    /** Identify the account and require the existing live MRP recurring Price in that account. */
    private function verifiedSeller(PendingRequest $stripe): array
    {
        $mrp = (string) config('services.stripe.subscription_price_id');
        if (! preg_match('/^price_[A-Za-z0-9]+$/D', $mrp)) {
            throw new DomainException('The existing MRP Stripe Price is not configured.');
        }
        $account = $stripe->get('account');
        $price = $stripe->get('prices/' . rawurlencode($mrp));
        $id = $account->json('id');
        if (! $account->successful() || $account->json('object') !== 'account' || ! is_string($id)
            || ! preg_match('/^acct_[A-Za-z0-9]+$/D', $id) || ! $price->successful()
            || $price->json('id') !== $mrp || $price->json('livemode') !== true || $price->json('type') !== 'recurring') {
            throw new DomainException('Stripe did not verify the existing live seller and MRP Price.');
        }

        return [
            'id' => $id,
            'name' => mb_substr((string) ($account->json('business_profile.name') ?? $account->json('settings.dashboard.display_name') ?? ''), 0, 180),
            'charges_enabled' => $account->json('charges_enabled') === true,
        ];
    }

    /** Use one stable private product, rejecting unexpected existing account state. */
    private function prepareProduct(PendingRequest $stripe, string $revision, bool $allowCreate = true): void
    {
        $response = $stripe->get('products/' . self::PRODUCT);
        if ($allowCreate && $response->status() === 404 && $response->json('error.code') === 'resource_missing') {
            $response = (clone $stripe)->withHeader('Idempotency-Key', $revision . '-product')->post('products', [
                'id' => self::PRODUCT,
                'active' => 'false',
                'name' => 'Foomake Referrals Pro',
                'description' => 'Premium WooCommerce referral operations by Foomake.',
                'unit_label' => 'website',
                'metadata' => ['foomake_catalog' => self::PURPOSE],
            ]);
        }
        if (! $response->successful() || $response->json('id') !== self::PRODUCT
            || $response->json('livemode') !== true || $response->json('active') !== false
            || $response->json('metadata.foomake_catalog') !== self::PURPOSE) {
            throw new DomainException('Stripe did not verify an inactive Foomake Referrals Pro product.');
        }
    }

    /** Resolve immutable lookup keys, including when a previous request stopped midway. */
    private function preparePrices(PendingRequest $stripe, array $manifest, array $mapped, bool $allowCreate = true): array
    {
        foreach (['USD', 'CAD'] as $currency) {
            foreach (['regular', 'founding'] as $schedule) {
                foreach (['month', 'year'] as $interval) {
                    $key = strtolower($currency) . '_' . $schedule . '_' . $interval;
                    $lookup = str_replace('-', '_', $manifest['revision']) . '_' . $key;
                    $tiers = [];
                    foreach ($manifest['tiers'] as $tier) {
                        $tiers[] = [
                            'up_to' => $tier['maximum'] === $manifest['maximum_sites'] ? 'inf' : $tier['maximum'],
                            'unit_amount' => $tier[$currency][$schedule][$interval],
                        ];
                    }

                    $id = $this->preparePrice($stripe, strtolower($currency), $interval, $lookup, $tiers, $allowCreate);
                    if (isset($mapped[$key]) && $mapped[$key] !== $id) {
                        throw new DomainException('The approved Stripe Price reference changed unexpectedly.');
                    }
                    $mapped[$key] = $id;
                }
            }
        }

        return $mapped;
    }

    /** Reconcile a price against the exact inactive live Stripe object. */
    private function preparePrice(PendingRequest $stripe, string $currency, string $interval, string $lookup, array $tiers, bool $allowCreate): string
    {
        $list = $stripe->get('prices', [
            'active' => 'false', 'lookup_keys' => [$lookup], 'expand' => ['data.tiers'], 'limit' => 2,
        ]);
        $found = $list->json('data');
        if (! $list->successful() || ! is_array($found) || count($found) > 1 || $list->json('has_more') !== false) {
            throw new DomainException('Stripe did not return a unique approved Price lookup.');
        }
        $price = $found[0] ?? null;
        if ($price === null) {
            if (! $allowCreate) {
                throw new DomainException('An approved inactive provider Price is missing. No replacement was created.');
            }
            $created = (clone $stripe)->withHeader('Idempotency-Key', $lookup)->post('prices', [
                'active' => 'false', 'product' => self::PRODUCT, 'currency' => $currency,
                'billing_scheme' => 'tiered', 'tiers_mode' => 'volume', 'recurring' => ['interval' => $interval],
                'tax_behavior' => 'exclusive', 'tiers' => $tiers, 'lookup_key' => $lookup, 'expand' => ['tiers'],
            ]);
            if (! $created->successful()) {
                throw new DomainException('Stripe could not prepare an inactive Referrals Pro Price.');
            }
            $price = $created->json();
        }

        $actual = $price['tiers'] ?? null;
        $actualTiers = is_array($actual) ? array_map(static fn (array $tier): array => [
            'up_to' => $tier['up_to'] ?? 'inf', 'unit_amount' => $tier['unit_amount'] ?? null,
        ], $actual) : [];
        $id = $price['id'] ?? null;
        if (! is_string($id) || ! preg_match('/^price_[A-Za-z0-9]+$/D', $id)
            || ($price['livemode'] ?? false) !== true || ($price['active'] ?? null) !== false
            || ($price['product'] ?? null) !== self::PRODUCT || ($price['lookup_key'] ?? null) !== $lookup
            || ($price['currency'] ?? null) !== $currency || ($price['recurring']['interval'] ?? null) !== $interval
            || ($price['recurring']['interval_count'] ?? null) !== 1 || ($price['recurring']['usage_type'] ?? null) !== 'licensed'
            || ($price['billing_scheme'] ?? null) !== 'tiered' || ($price['tiers_mode'] ?? null) !== 'volume'
            || ($price['tax_behavior'] ?? null) !== 'exclusive' || $actualTiers !== $tiers
            || collect($actual)->contains(static fn (array $tier): bool => ! empty($tier['flat_amount']))) {
            throw new DomainException('The Stripe Price does not match the approved inactive volume schedule.');
        }

        return $id;
    }

    /** Refuse silently altered approved amounts or missing migrations. */
    private function record(array $manifest, bool $lock = false): object
    {
        $query = DB::table(self::TABLE)->where('revision', $manifest['revision']);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        if (! $row || ! hash_equals($row->manifest_digest, hash('sha256', $this->source()))) {
            throw new DomainException('Run the approved Referrals Pro catalog migration before preparing prices.');
        }

        return $row;
    }

    private function source(): string
    {
        return file_get_contents(database_path('data/referrals-pro-launch-prices.json'));
    }
}
