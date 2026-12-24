<?php

namespace App\Support\Billing;

use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Synchronize Stripe billing state into tenant access records.
 */
class StripeBillingService
{
    /**
     * Cached subscription plan label for the current request.
     */
    private ?string $subscriptionPlanLabel = null;

    /**
     * Reconcile the tenant already bound to this subscription using Stripe's current state.
     */
    public function syncSubscription(string $subscriptionId): ?Tenant
    {
        return DB::transaction(function () use ($subscriptionId): ?Tenant {
            $tenant = Tenant::query()->where('billing_provider', 'stripe')
                ->where('billing_provider_subscription_id', $subscriptionId)
                ->lockForUpdate()
                ->first();

            if (! $tenant) {
                return null;
            }

            // Keep events produced while the provider read was in flight eligible for projection.
            $readStartedAt = now()->timestamp;
            $subscription = $this->retrieveSubscription($subscriptionId);

            return $this->matchesSubscription($tenant, $subscription, $subscriptionId)
                ? $this->storeSubscription($tenant, $subscription, max($readStartedAt, (int) $tenant->stripe_subscription_event_at))
                : null;
        }, 3);
    }

    /**
     * Record checkout identifiers without granting or extending paid access.
     *
     * @param array<string, mixed> $session
     */
    public function applyCheckoutSession(array $session, int $createdAt): ?Tenant
    {
        if (($session['mode'] ?? null) !== 'subscription' || ($session['status'] ?? null) !== 'complete') {
            return null;
        }

        $customer = $session['customer'] ?? null;
        $subscription = $session['subscription'] ?? null;
        $tenant = $this->resolveTenant($session);
        if (! $tenant || ! is_string($customer) || $customer === '' || ! is_string($subscription) || $subscription === ''
            || ($session['client_reference_id'] ?? null) !== (string) $tenant->id
            || ! $this->matchesOwner($tenant, $customer, $subscription)) {
            return null;
        }

        $replacesExisting = $tenant->billing_provider_subscription_id !== null
            && $tenant->billing_provider_subscription_id !== $subscription;

        if ($replacesExisting) {
            if (! $this->canReplaceSubscription($tenant, $createdAt)) {
                return null;
            }

            // A completed checkout can arrive after another event. The new subscription must still
            // belong to this tenant and customer, and must not itself have already terminated.
            $current = $this->retrieveSubscription($subscription);
            if (! $this->matchesSubscription($tenant, $current, $subscription)
                || in_array($current['status'] ?? null, ['canceled', 'incomplete_expired'], true)) {
                return null;
            }
        }

        $tenant->forceFill([
            'billing_provider' => 'stripe',
            'billing_provider_customer_id' => $customer,
            'billing_provider_subscription_id' => $subscription,
        ])->save();

        if ($replacesExisting) {
            $tenant->forceFill([
                'billing_subscription_status' => null,
                'billing_subscription_ends_at' => null,
                'stripe_subscription_event_at' => $createdAt,
            ])->save();
        }

        return $tenant;
    }

    /**
     * Apply an ordered subscription projection. Resolve same-second ambiguity from Stripe.
     *
     * @param array<string, mixed> $subscription
     */
    public function applySubscription(array $subscription, int $createdAt): ?Tenant
    {
        $tenant = $this->resolveTenant($subscription);
        $id = $subscription['id'] ?? null;
        if (! $tenant || ! is_string($id) || $id === '' || ! $this->matchesSubscription($tenant, $subscription, $id)
            || (! $this->canReplaceSubscription($tenant, $createdAt)
                && $tenant->billing_provider_subscription_id !== null
                && $tenant->billing_provider_subscription_id !== $id)) {
            return null;
        }

        $last = (int) $tenant->stripe_subscription_event_at;
        if ($createdAt < $last) {
            return $tenant;
        }

        if ($createdAt === $last) {
            $subscription = $this->retrieveSubscription($id);
            if (! $this->matchesSubscription($tenant, $subscription, $id)) {
                throw new RuntimeException('Stripe subscription identity did not match its billing record.');
            }
        }

        return $this->storeSubscription($tenant, $subscription, $createdAt);
    }

    /** @param array<string, mixed> $subscription */
    private function storeSubscription(Tenant $tenant, array $subscription, int $createdAt): Tenant
    {
        $tenant->forceFill([
            'billing_provider' => 'stripe',
            'billing_provider_customer_id' => $subscription['customer'],
            'billing_provider_subscription_id' => $subscription['id'],
            'billing_subscription_status' => $this->normalizedStatus((string) ($subscription['status'] ?? '')),
            'billing_subscription_ends_at' => $this->subscriptionEndsAt($subscription),
            'stripe_subscription_event_at' => $createdAt,
        ])->save();

        return $tenant;
    }

    /** @return array<string, mixed> */
    private function retrieveSubscription(string $id): array
    {
        return $this->stripeObject('https://api.stripe.com/v1/subscriptions/' . rawurlencode($id)) ?? [];
    }

    /** @param array<string, mixed> $subscription */
    private function matchesSubscription(Tenant $tenant, array $subscription, string $id): bool
    {
        $metadata = $subscription['metadata']['tenant_id'] ?? null;
        $customer = $subscription['customer'] ?? null;

        return ($subscription['id'] ?? null) === $id
            && ($metadata === null || (string) $metadata === (string) $tenant->id)
            && is_string($customer) && $customer !== ''
            && $this->matchesOwner($tenant, $customer, $id);
    }

    /**
     * Ignore events whose provider identifiers already belong to a different tenant.
     */
    private function matchesOwner(Tenant $tenant, string $customer, string $subscription): bool
    {
        if ($tenant->billing_provider_customer_id !== null && $tenant->billing_provider_customer_id !== $customer) {
            return false;
        }

        return ! Tenant::query()->whereKeyNot($tenant->id)
            ->where(function ($query) use ($customer, $subscription): void {
                $query->where('billing_provider_customer_id', $customer)
                    ->orWhere('billing_provider_subscription_id', $subscription);
            })->exists();
    }

    /** Determine whether a newer provider event can replace a terminated subscription. */
    private function canReplaceSubscription(Tenant $tenant, int $createdAt): bool
    {
        return $createdAt > (int) $tenant->stripe_subscription_event_at
            && in_array($tenant->billing_subscription_status, [
                Tenant::BILLING_SUBSCRIPTION_STATUS_CANCELED,
                Tenant::BILLING_SUBSCRIPTION_STATUS_INCOMPLETE_EXPIRED,
            ], true);
    }

    /**
     * Resolve the current configured subscription plan label.
     */
    public function subscriptionPlanLabel(): ?string
    {
        if ($this->subscriptionPlanLabel !== null) {
            return $this->subscriptionPlanLabel;
        }

        $secret = (string) config('services.stripe.secret');
        $priceId = (string) config('services.stripe.subscription_price_id');

        if ($secret === '' || $priceId === '') {
            return null;
        }

        $price = $this->stripeObject(
            sprintf('https://api.stripe.com/v1/prices/%s?expand[]=product', rawurlencode($priceId))
        );

        if (! is_array($price)) {
            return null;
        }

        $product = is_array($price['product'] ?? null) ? $price['product'] : null;

        $label = trim((string) ($product['name'] ?? $price['nickname'] ?? $price['id'] ?? ''));

        $this->subscriptionPlanLabel = $label !== '' ? $label : null;

        return $this->subscriptionPlanLabel;
    }

    /**
     * Read renewal details only for the Stripe subscription already bound to this tenant.
     *
     * @return array{interval: ?string, cancelAtPeriodEnd: bool, trialEnd: ?int}|null
     */
    public function tenantSubscriptionTerms(Tenant $tenant): ?array
    {
        $id = $tenant->billing_provider_subscription_id;
        if ($tenant->billing_provider !== 'stripe' || ! is_string($id) || ! str_starts_with($id, 'sub_')) {
            return null;
        }

        $subscription = $this->retrieveSubscription($id);
        if (! $this->matchesSubscription($tenant, $subscription, $id)) {
            return null;
        }

        $items = data_get($subscription, 'items.data', []);
        $price = (string) config('services.stripe.subscription_price_id');
        $items = collect($items)->filter(static fn (mixed $item): bool => data_get($item, 'price.id') === $price);
        $interval = $items->count() === 1 && data_get($items->first(), 'price.recurring.interval_count') === 1
            ? data_get($items->first(), 'price.recurring.interval') : null;

        return [
            'interval' => in_array($interval, ['day', 'week', 'month', 'year'], true) ? $interval : null,
            'cancelAtPeriodEnd' => ($subscription['cancel_at_period_end'] ?? false) === true,
            'trialEnd' => is_int($subscription['trial_end'] ?? null) ? $subscription['trial_end'] : null,
        ];
    }

    /** Read the active recurring price used by the existing MRP checkout. */
    public function publishedSubscriptionPrice(): ?array
    {
        $id = (string) config('services.stripe.subscription_price_id');
        if (! str_starts_with($id, 'price_') || blank(config('services.stripe.secret'))) {
            return null;
        }
        $price = $this->stripeObject('https://api.stripe.com/v1/prices/' . rawurlencode($id));
        $interval = data_get($price, 'recurring.interval');
        if (($price['id'] ?? null) !== $id || ($price['active'] ?? null) !== true
            || ! is_int($price['unit_amount'] ?? null)
            || ! in_array($price['currency'] ?? null, ['cad', 'usd'], true)
            || ! in_array($interval, ['day', 'week', 'month', 'year'], true)
            || data_get($price, 'recurring.interval_count') !== 1) {
            return null;
        }

        return ['currency' => strtoupper($price['currency']), 'amount' => $price['unit_amount'], 'interval' => $interval];
    }

    /**
     * Fetch and decode a Stripe object.
     *
     * @return array<string, mixed>|null
     */
    private function stripeObject(string $url): ?array
    {
        $secret = (string) config('services.stripe.secret');

        if ($secret === '') {
            throw new RuntimeException('Stripe billing is not configured.');
        }

        $response = Http::acceptJson()
            ->withToken($secret)
            ->get($url);

        if ($response->failed()) {
            throw new RuntimeException('Stripe billing state could not be synchronized.');
        }

        $object = $response->json();

        return is_array($object) ? $object : null;
    }

    /**
     * Resolve the tenant referenced by a Stripe object.
     *
     * @param array<string, mixed> $object
     */
    private function resolveTenant(array $object): ?Tenant
    {
        $metadata = is_array($object['metadata'] ?? null) ? $object['metadata'] : [];
        $tenantId = (int) ($metadata['tenant_id'] ?? $object['client_reference_id'] ?? 0);

        if ($tenantId > 0) {
            return Tenant::query()->lockForUpdate()->find($tenantId);
        }

        $subscriptionId = (string) ($object['id'] ?? $object['subscription'] ?? '');
        $customerId = (string) ($object['customer'] ?? '');

        $tenant = null;

        if ($subscriptionId !== '') {
            $tenant = Tenant::query()
                ->where('billing_provider', 'stripe')
                ->where('billing_provider_subscription_id', $subscriptionId)
                ->lockForUpdate()
                ->first();
        }

        if (! $tenant && $customerId !== '') {
            $tenant = Tenant::query()
                ->where('billing_provider', 'stripe')
                ->where('billing_provider_customer_id', $customerId)
                ->lockForUpdate()
                ->first();
        }

        if (! $tenant) {
            Log::warning('Stripe billing object could not resolve tenant.', [
                'stripe_object_id' => $object['id'] ?? null,
                'stripe_customer_id' => $object['customer'] ?? null,
            ]);
        }

        return $tenant;
    }

    /**
     * Normalize Stripe subscription statuses into canonical tenant billing statuses.
     */
    private function normalizedStatus(string $status): ?string
    {
        return match ($status) {
            Tenant::BILLING_SUBSCRIPTION_STATUS_ACTIVE,
            Tenant::BILLING_SUBSCRIPTION_STATUS_TRIALING,
            Tenant::BILLING_SUBSCRIPTION_STATUS_INCOMPLETE,
            Tenant::BILLING_SUBSCRIPTION_STATUS_INCOMPLETE_EXPIRED,
            Tenant::BILLING_SUBSCRIPTION_STATUS_PAST_DUE,
            Tenant::BILLING_SUBSCRIPTION_STATUS_CANCELED,
            Tenant::BILLING_SUBSCRIPTION_STATUS_UNPAID,
            Tenant::BILLING_SUBSCRIPTION_STATUS_PAUSED => $status,
            default => null,
        };
    }

    /**
     * Resolve the local subscription access end timestamp.
     *
     * @param array<string, mixed> $subscription
     */
    private function subscriptionEndsAt(array $subscription): ?Carbon
    {
        $endedAt = (int) ($subscription['ended_at'] ?? $subscription['current_period_end'] ?? 0);

        if ($endedAt > 0) {
            return Carbon::createFromTimestamp($endedAt);
        }

        // Earlier API versions supplied the deadline at the subscription level.
        if (! array_key_exists('items', $subscription)) {
            return null;
        }

        $items = data_get($subscription, 'items.data');
        if (is_array($items) && data_get($subscription, 'items.has_more') === false) {
            $priceId = (string) config('services.stripe.subscription_price_id');
            $mrpItems = $priceId === '' ? [] : array_filter(
                $items,
                static fn (mixed $item): bool => data_get($item, 'price.id') === $priceId,
            );
            $periods = array_unique(array_map(
                static fn (mixed $item): int => (int) data_get($item, 'current_period_end', 0),
                $mrpItems === [] ? $items : $mrpItems,
            ));
            $period = reset($periods);
            if (count($periods) === 1 && $period > 0) {
                return Carbon::createFromTimestamp($period);
            }
        }

        if (in_array($subscription['status'] ?? null, [
            Tenant::BILLING_SUBSCRIPTION_STATUS_ACTIVE,
            Tenant::BILLING_SUBSCRIPTION_STATUS_TRIALING,
        ], true)) {
            throw new RuntimeException('Stripe did not provide an unambiguous MRP billing period.');
        }

        return null;
    }
}
