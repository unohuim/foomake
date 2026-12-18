<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Create durable event and billing ownership safeguards. */
    public function up(): void
    {
        foreach (['billing_provider_customer_id', 'billing_provider_subscription_id'] as $column) {
            $duplicate = DB::table('tenants')->select($column)->whereNotNull($column)
                ->groupBy($column)->havingRaw('COUNT(*) > 1')->first();
            if ($duplicate !== null) {
                throw new RuntimeException('Resolve duplicate tenant billing provider bindings before migrating.');
            }
        }

        Schema::table('tenants', function (Blueprint $table): void {
            $table->unique('billing_provider_customer_id', 'tenants_billing_customer_owner_unique');
            $table->unique('billing_provider_subscription_id', 'tenants_billing_subscription_owner_unique');
            $table->unsignedBigInteger('stripe_subscription_event_at')->nullable();
        });

        Schema::create('stripe_webhook_events', function (Blueprint $table): void {
            $table->string('event_id', 128)->primary();
            $table->unsignedBigInteger('provider_created_at');
        });
    }

    /** Remove the Stripe event record and ordering marker. */
    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropUnique('tenants_billing_customer_owner_unique');
            $table->dropUnique('tenants_billing_subscription_owner_unique');
            $table->dropColumn('stripe_subscription_event_at');
        });

        Schema::dropIfExists('stripe_webhook_events');
    }
};
