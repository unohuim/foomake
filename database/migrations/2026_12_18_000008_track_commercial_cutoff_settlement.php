<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Record verified in-flight renewals and quarantine unallocated settlement evidence. */
    public function up(): void
    {
        Schema::table('commercial_billing_agreements', function (Blueprint $table): void {
            $table->boolean('renewal_payment_pending')->default(false);
        });
        Schema::create('commercial_cutoff_payment_exceptions', function (Blueprint $table): void {
            $table->string('invoice_id', 128)->primary();
            $table->uuid('agreement_id')->index();
            $table->string('subscription_id', 128);
            $table->string('currency', 3);
            $table->unsignedBigInteger('amount_paid');
            $table->unsignedBigInteger('settled_at');
            $table->unsignedBigInteger('canceled_at');
        });
        Schema::create('commercial_cutoff_subscriptions', function (Blueprint $table): void {
            $table->string('subscription_id', 128)->primary();
            $table->uuid('agreement_id')->index();
            $table->string('customer_id', 128);
            $table->string('paid_invoice_id', 128)->nullable();
            $table->string('renewal_invoice_id', 128)->nullable();
            $table->string('price_id', 128);
            $table->string('currency', 3);
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('paid_through');
            $table->unsignedBigInteger('renewal_period_end')->nullable();
            $table->unsignedBigInteger('canceled_at');
        });
    }

    /** Remove the cutoff settlement projection. */
    public function down(): void
    {
        Schema::dropIfExists('commercial_cutoff_payment_exceptions');
        Schema::dropIfExists('commercial_cutoff_subscriptions');
        Schema::table('commercial_billing_agreements', function (Blueprint $table): void {
            $table->dropColumn('renewal_payment_pending');
        });
    }
};
