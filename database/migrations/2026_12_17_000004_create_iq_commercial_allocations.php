<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Persist the initial paid assignment to the actual purchasing installation. */
    public function up(): void
    {
        Schema::create('iq_commercial_allocations', function (Blueprint $table): void {
            $table->foreignUuid('agreement_id')->primary()->constrained('commercial_billing_agreements')->cascadeOnDelete();
            $table->foreignUuid('installation_id')->constrained('iq_installations')->cascadeOnDelete();
            $table->unsignedBigInteger('issued_at');
        });
    }

    /** Remove the initial commercial assignment records. */
    public function down(): void
    {
        Schema::dropIfExists('iq_commercial_allocations');
    }
};
