<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Store the reserved commercial terms separately from legacy MRP billing. */
    public function up(): void
    {
        Schema::create('commercial_billing_agreements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained();
            $table->string('product_id', 64);
            $table->string('price_id', 128);
            $table->string('currency', 3);
            $table->string('interval', 8);
            $table->unsignedInteger('quantity');
            $table->string('stripe_checkout_id', 128)->nullable()->unique();
            $table->text('stripe_checkout_url')->nullable();
            $table->string('stripe_subscription_id', 128)->nullable()->unique();
            $table->string('stripe_customer_id', 128)->nullable();
            $table->string('last_paid_invoice_id', 128)->nullable()->unique();
            $table->unsignedBigInteger('paid_through')->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            $table->unique(['tenant_id', 'product_id'], 'commercial_agreement_tenant_product_unique');
        });
    }

    /** Drop the sandbox commercial billing agreement store. */
    public function down(): void
    {
        Schema::dropIfExists('commercial_billing_agreements');
    }
};
