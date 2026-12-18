<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Start case-text retention on closure and retain the staff actions on each attachment. */
    public function up(): void
    {
        Schema::table('iq_support_submissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('retain_until')->nullable()->change();
            $table->unsignedBigInteger('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
        });
        Schema::table('iq_support_uploads', function (Blueprint $table): void {
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->unsignedBigInteger('reviewed_at')->nullable();
            $table->string('review_reason', 500)->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->unsignedBigInteger('deleted_at')->nullable();
        });
    }

    /** Restore a bounded legacy expiry for any open sandbox case. */
    public function down(): void
    {
        DB::table('iq_support_submissions')->whereNull('retain_until')->update(['retain_until' => now()->addDay()->timestamp]);
        Schema::table('iq_support_uploads', function (Blueprint $table): void {
            $table->dropColumn(['reviewed_by', 'reviewed_at', 'review_reason', 'deleted_by', 'deleted_at']);
        });
        Schema::table('iq_support_submissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('retain_until')->nullable(false)->change();
            $table->dropColumn(['closed_at', 'closed_by']);
        });
    }
};
