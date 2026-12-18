<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CommercialCatalogProduct;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Record publisher price drafts without authorizing a change in customer billing.
 */
final class IqPriceDraftController extends Controller
{
    /** Store an immutable revision after checking the current catalog revision. */
    public function store(Request $request, string $productId): RedirectResponse
    {
        Gate::authorize('commercial-publisher-manage');

        $input = $request->validate([
            'password' => ['required', 'current_password:web'],
            'expected_revision' => ['required', 'integer', 'min:0'],
            'annual_suggested_discount_bps' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'tiers' => ['required', 'array', 'list', 'max:100'],
            'tiers.*' => ['required', 'array:currency,interval,minimum_sites,maximum_sites,unit_amount'],
            'tiers.*.currency' => ['required', Rule::in(['USD', 'CAD'])],
            'tiers.*.interval' => ['required', Rule::in(['month', 'year'])],
            'tiers.*.minimum_sites' => ['required', 'integer', 'min:1', 'max:1000000'],
            'tiers.*.maximum_sites' => ['present', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'tiers.*.unit_amount' => ['required', 'integer', 'min:1', 'max:2000000000'],
        ]);

        [$tiers, $warnings] = $this->priceRanges($input['tiers']);

        DB::transaction(function () use ($request, $productId, $input, $tiers, $warnings): void {
            $product = CommercialCatalogProduct::query()->where('slug', $productId)->lockForUpdate()->firstOrFail();
            abort_unless($product->revision === (int) $input['expected_revision'], 409, 'Refresh this product before drafting prices.');

            $product->revision++;
            $product->save();
            $product->priceDrafts()->create([
                'created_by_user_id' => $request->user()->id,
                'product_revision' => $product->revision,
                'annual_suggested_discount_bps' => (int) ($input['annual_suggested_discount_bps'] ?? 2700),
                'tiers' => $tiers,
                'warnings' => $warnings,
            ]);
        }, 3);

        return redirect()->route('admin.iq-commercial.catalog');
    }

    /**
     * Validate independent ranges and report anomalies using full-volume totals in minor units.
     *
     * @param list<array<string, mixed>> $raw
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function priceRanges(array $raw): array
    {
        $tiers = array_map(static fn (array $tier): array => [
            'currency' => $tier['currency'],
            'interval' => $tier['interval'],
            'minimum_sites' => (int) $tier['minimum_sites'],
            'maximum_sites' => $tier['maximum_sites'] === null ? null : (int) $tier['maximum_sites'],
            'unit_amount' => (int) $tier['unit_amount'],
        ], $raw);
        usort($tiers, static fn (array $left, array $right): int =>
            [$left['currency'], $left['interval'], $left['minimum_sites']]
            <=> [$right['currency'], $right['interval'], $right['minimum_sites']]);

        $previous = null;
        $warnings = [];
        foreach ($tiers as $tier) {
            $minimum = $tier['minimum_sites'];
            $maximum = $tier['maximum_sites'];
            if ($maximum !== null && $maximum < $minimum) {
                throw ValidationException::withMessages(['tiers' => 'A maximum quantity must be at least the minimum.']);
            }

            if ($previous !== null && $previous['currency'] === $tier['currency'] && $previous['interval'] === $tier['interval']) {
                $priorMaximum = $previous['maximum_sites'];
                if ($priorMaximum === null || $minimum <= $priorMaximum) {
                    throw ValidationException::withMessages(['tiers' => 'Quantity ranges must not overlap for the same currency and interval.']);
                }

                $previousTotal = $priorMaximum * $previous['unit_amount'];
                $nextTotal = $minimum * $tier['unit_amount'];
                if ($nextTotal < $previousTotal) {
                    $warnings[] = [
                        'currency' => $tier['currency'],
                        'interval' => $tier['interval'],
                        'previous_sites' => $priorMaximum,
                        'next_sites' => $minimum,
                        'previous_total' => $previousTotal,
                        'next_total' => $nextTotal,
                    ];
                }
            }

            $previous = $tier;
        }

        return [$tiers, $warnings];
    }
}
