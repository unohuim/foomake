<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Preserve the approved client beneficiary and connection generation through payment. */
    public function up(): void
    {
        Schema::table('iq_checkout_quotes', function (Blueprint $table): void {
            $table->uuid('agency_client_id')->nullable();
            $table->text('agency_new_client_name')->nullable();
            $table->unsignedBigInteger('agency_connection_revision')->nullable();
        });
    }

    /** Remove the beneficiary evidence recorded by client quotes. */
    public function down(): void
    {
        Schema::table('iq_checkout_quotes', fn (Blueprint $table) => $table->dropColumn([
            'agency_client_id', 'agency_new_client_name', 'agency_connection_revision',
        ]));
    }
};
