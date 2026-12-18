<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Preserve installed assignments and allow a separate revisioned slot for each website. */
    public function up(): void
    {
        Schema::create('iq_commercial_allocations_next', function (Blueprint $table): void {
            $table->foreignUuid('agreement_id')->constrained('commercial_billing_agreements')->cascadeOnDelete();
            $table->foreignUuid('installation_id')->constrained('iq_installations')->cascadeOnDelete();
            $table->primary(['agreement_id', 'installation_id']);
            $table->unsignedBigInteger('issued_at');
            $table->unsignedBigInteger('assignment_revision')->default(1);
            $table->unsignedBigInteger('priority_position')->default(0);
            $table->unsignedBigInteger('deactivated_at')->nullable();
        });
        DB::table('iq_commercial_allocations_next')->insertUsing(
            ['agreement_id', 'installation_id', 'issued_at', 'assignment_revision'],
            DB::table('iq_commercial_allocations')->select('agreement_id', 'installation_id', 'issued_at', 'assignment_revision')
        );
        Schema::drop('iq_commercial_allocations');
        Schema::rename('iq_commercial_allocations_next', 'iq_commercial_allocations');
        Schema::table('commercial_billing_agreements', function (Blueprint $table): void {
            $table->unsignedBigInteger('allocation_revision')->default(0);
        });
        Schema::table('iq_agency_site_operations', function (Blueprint $table): void {
            $table->json('response')->nullable();
        });
        Schema::table('iq_billing_changes', function (Blueprint $table): void {
            $table->json('deactivated_site_ids')->nullable();
        });
    }

    /** Require explicit data reconciliation before restoring the single-assignment schema. */
    public function down(): void
    {
        if (DB::table('commercial_billing_agreements')->where('allocation_revision', '>', 0)->exists()
            || DB::table('iq_commercial_allocations')->select('agreement_id')->groupBy('agreement_id')
                ->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Reconcile revised IQ allocations before restoring single-assignment storage.');
        }
        Schema::create('iq_commercial_allocations_previous', function (Blueprint $table): void {
            $table->foreignUuid('agreement_id')->primary()->constrained('commercial_billing_agreements')->cascadeOnDelete();
            $table->foreignUuid('installation_id')->constrained('iq_installations')->cascadeOnDelete();
            $table->unsignedBigInteger('issued_at');
            $table->unsignedBigInteger('assignment_revision')->default(1);
        });
        DB::table('iq_commercial_allocations_previous')->insertUsing(
            ['agreement_id', 'installation_id', 'issued_at', 'assignment_revision'],
            DB::table('iq_commercial_allocations')->select('agreement_id', 'installation_id', 'issued_at', 'assignment_revision')
        );
        Schema::drop('iq_commercial_allocations');
        Schema::rename('iq_commercial_allocations_previous', 'iq_commercial_allocations');
        Schema::table('commercial_billing_agreements', fn (Blueprint $table) => $table->dropColumn('allocation_revision'));
        Schema::table('iq_agency_site_operations', fn (Blueprint $table) => $table->dropColumn('response'));
        Schema::table('iq_billing_changes', fn (Blueprint $table) => $table->dropColumn('deactivated_site_ids'));
    }
};
