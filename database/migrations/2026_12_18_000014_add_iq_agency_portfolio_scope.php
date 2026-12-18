<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Persist tenant-owned client labels and distinguish trusted agency installations from client sites. */
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->boolean('iq_agency_enabled')->default(false);
        });
        Schema::create('iq_agency_clients', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->text('name');
            $table->unique(['tenant_id', 'id']);
        });
        Schema::table('iq_installations', function (Blueprint $table): void {
            $table->uuid('agency_client_id')->nullable();
            $table->unsignedBigInteger('agency_management_revision')->nullable();
            $table->foreign(['tenant_id', 'agency_client_id'], 'iq_installation_agency_scope')
                ->references(['tenant_id', 'id'])->on('iq_agency_clients')->restrictOnDelete();
        });
        Schema::table('iq_commercial_allocations', function (Blueprint $table): void {
            $table->unsignedBigInteger('assignment_revision')->default(1);
        });
        Schema::create('iq_agency_site_operations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('management_id');
            $table->unsignedBigInteger('management_revision');
            $table->uuid('site_id');
            $table->uuid('destination_id');
            $table->uuid('agreement_id');
            $table->string('request_digest', 64)->unique();
            $table->string('body_digest', 64);
            $table->unsignedBigInteger('effective_at');
        });
    }

    /** Remove the initial portfolio scope and leave the connection and paid assignment records in place. */
    public function down(): void
    {
        Schema::dropIfExists('iq_agency_site_operations');
        Schema::table('iq_commercial_allocations', function (Blueprint $table): void {
            $table->dropColumn('assignment_revision');
        });
        Schema::table('iq_installations', function (Blueprint $table): void {
            $table->dropForeign('iq_installation_agency_scope');
            $table->dropColumn(['agency_client_id', 'agency_management_revision']);
        });
        Schema::dropIfExists('iq_agency_clients');
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn('iq_agency_enabled');
        });
    }
};
