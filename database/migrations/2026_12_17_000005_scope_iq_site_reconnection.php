<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Add the recovery precondition and namespace declared websites by tenant. */
    public function up(): void
    {
        $this->rekey(true);
        Schema::table('iq_installations', function (Blueprint $table): void {
            $table->unsignedBigInteger('connection_revision')->default(0);
        });
        Schema::table('iq_installation_enrollments', function (Blueprint $table): void {
            $table->uuid('recovery_installation_id')->nullable();
            $table->unsignedBigInteger('recovery_revision')->nullable();
        });
        Schema::table('iq_checkout_quotes', function (Blueprint $table): void {
            $table->foreignUuid('installation_id')->nullable()->constrained('iq_installations')->nullOnDelete();
        });
        DB::table('iq_checkout_quotes')->update([
            'installation_id' => DB::table('iq_installations')->select('id')
                ->whereColumn('iq_installations.installation_uuid', 'iq_checkout_quotes.installation_uuid')
                ->whereColumn('iq_installations.tenant_id', 'iq_checkout_quotes.tenant_id'),
        ]);
        Schema::table('iq_human_sessions', function (Blueprint $table): void {
            $table->unsignedBigInteger('recovery_consumed_at')->nullable();
        });
    }

    /** Restore the legacy uniqueness rule only where all site declarations fit it. */
    public function down(): void
    {
        $this->rekey(false);
        Schema::table('iq_checkout_quotes', fn (Blueprint $table) => $table->dropConstrainedForeignId('installation_id'));
        Schema::table('iq_installations', fn (Blueprint $table) => $table->dropColumn('connection_revision'));
        Schema::table('iq_installation_enrollments', fn (Blueprint $table) => $table->dropColumn(['recovery_installation_id', 'recovery_revision']));
        Schema::table('iq_human_sessions', fn (Blueprint $table) => $table->dropColumn('recovery_consumed_at'));
    }

    /** Validate existing assignments before replacing their stored lookup keys. */
    private function rekey(bool $scoped): void
    {
        DB::transaction(function () use ($scoped): void {
            $digests = [];
            foreach (DB::table('iq_installations')->orderBy('id')->lockForUpdate()->cursor() as $site) {
                $key = $scoped ? $site->tenant_id . ':' . explode('://', $site->site_url, 2)[1] : $site->site_url;
                $digest = hash('sha256', $key);
                if (isset($digests[$digest])) {
                    throw new RuntimeException('Conflicting IQ site assignments require reconciliation before changing lookup scope.');
                }
                $digests[$digest] = $site->id;
            }
            foreach ($digests as $digest => $id) {
                DB::table('iq_installations')->where('id', $id)->update(['site_digest' => $digest]);
            }
        }, 3);
    }
};
