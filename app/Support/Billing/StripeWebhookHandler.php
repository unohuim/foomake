<?php

namespace App\Support\Billing;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Verify and apply Stripe webhook events that affect tenant billing access.
 */
class StripeWebhookHandler
{
    private const SIGNATURE_TOLERANCE_SECONDS = 300;

    /**
     * Create a new webhook handler instance.
     */
    public function __construct(
        private readonly StripeBillingService $billingService,
        private readonly CommercialStripeBilling $commercialBilling,
    )
    {
    }

    /**
     * Verify and apply the webhook request exactly once per provider event.
     */
    public function handle(Request $request, ?string $commercialSecret = null): void
    {
        $payload = $request->getContent();
        $this->verifySignature($payload, (string) $request->header('Stripe-Signature'),
            $commercialSecret ?? (string) config('services.stripe.webhook_secret'));

        $event = json_decode($payload, true);
        $eventId = $event['id'] ?? null;
        $createdAt = $event['created'] ?? null;
        $type = $event['type'] ?? null;
        $object = $event['data']['object'] ?? null;

        if (! is_string($eventId) || $eventId === '' || strlen($eventId) > 128
            || ! is_int($createdAt) || $createdAt <= 0 || ! is_string($type) || ! is_array($object)) {
            throw new HttpException(400, 'Invalid Stripe event.');
        }

        $agreementId = $object['parent']['subscription_details']['metadata'][CommercialStripeBilling::AGREEMENT_METADATA]
            ?? $object['subscription_details']['metadata'][CommercialStripeBilling::AGREEMENT_METADATA] ?? null;
        $commercialMode = CommercialStripeBilling::enabled()
            && ($event['livemode'] ?? null) === CommercialStripeBilling::liveMode()
            && ($object['livemode'] ?? null) === CommercialStripeBilling::liveMode();
        $commercialPayment = in_array($type, ['invoice.payment_succeeded', 'invoice.payment_failed'], true)
            && is_string($agreementId) && $commercialMode;
        $expirationAgreement = $object['metadata'][CommercialStripeBilling::AGREEMENT_METADATA] ?? null;
        if ($commercialSecret !== null && (! CommercialStripeBilling::liveMode() || ! $commercialMode
            || (! $commercialPayment && ! (is_string($expirationAgreement) && in_array($type, [
                'checkout.session.completed', 'checkout.session.expired', 'customer.subscription.updated', 'customer.subscription.deleted',
            ], true))))) {
            return;
        }
        if ($commercialMode && CommercialStripeBilling::liveMode() && is_string($expirationAgreement)
            && in_array($type, ['checkout.session.completed', 'checkout.session.expired'], true)) {
            $this->commercialBilling->bindLiveCheckout($object, $expirationAgreement);
        }
        if ($type === 'checkout.session.expired' && $commercialMode
            && is_string($expirationAgreement) && is_string($object['id'] ?? null)) {
            $this->commercialBilling->handoverCheckoutProgress($expirationAgreement, $object['id']);

            return;
        }
        if ($commercialMode && CommercialStripeBilling::liveMode() && is_string($expirationAgreement)
            && is_string($object['id'] ?? null) && in_array($type, ['customer.subscription.updated', 'customer.subscription.deleted'], true)) {
            $this->commercialBilling->reconcileLiveNonrenewal($expirationAgreement, $object['id']);

            return;
        }

        if (! $commercialPayment && ! in_array($type, [
            'checkout.session.completed',
            'customer.subscription.created',
            'customer.subscription.updated',
            'customer.subscription.deleted',
        ], true)) {
            return;
        }

        if (! $commercialPayment && array_key_exists(CommercialStripeBilling::AGREEMENT_METADATA, (array) ($object['metadata'] ?? []))) {
            return;
        }

        DB::transaction(function () use ($eventId, $createdAt, $type, $object, $commercialPayment, $agreementId): void {
            $inserted = DB::table('stripe_webhook_events')->insertOrIgnore([
                'event_id' => $eventId,
                'provider_created_at' => $createdAt,
            ]);

            if ($inserted === 0) {
                return;
            }

            if ($commercialPayment) {
                if ($type === 'invoice.payment_failed') {
                    $this->commercialBilling->recordFailedRenewal($object, $agreementId, $createdAt);
                } else {
                    $this->commercialBilling->applyPaidInvoice($object, $agreementId);
                }

                return;
            }

            if ($type === 'checkout.session.completed') {
                $this->billingService->applyCheckoutSession($object, $createdAt);

                return;
            }

            $this->billingService->applySubscription($object, $createdAt);
        }, 3);
    }

    /**
     * Verify the Stripe timestamp and raw-body signature, allowing overlap signatures.
     */
    private function verifySignature(string $payload, string $signatureHeader, string $secret): void
    {
        if ($secret === '') {
            throw new HttpException(500, 'Stripe webhook secret is not configured.');
        }

        $parts = [];
        foreach (explode(',', $signatureHeader) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            $parts[$key][] = $value;
        }

        $timestamps = $parts['t'] ?? [];
        $timestamp = $timestamps[0] ?? '';
        if (count($timestamps) !== 1 || ! ctype_digit($timestamp)
            || abs(now()->timestamp - (int) $timestamp) > self::SIGNATURE_TOLERANCE_SECONDS) {
            throw new HttpException(400, 'Invalid Stripe signature timestamp.');
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
        foreach ($parts['v1'] ?? [] as $signature) {
            if (hash_equals($expected, $signature)) {
                return;
            }
        }

        throw new HttpException(400, 'Invalid Stripe signature.');
    }
}
