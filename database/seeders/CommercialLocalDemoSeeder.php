<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\CommercialCatalogProduct;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use LogicException;

/**
 * Seed an isolated, disposable SQLite workspace for local IQ review.
 */
final class CommercialLocalDemoSeeder extends Seeder
{
    /** Populate synthetic identities and unpublished or announced catalog examples. */
    public function run(): void
    {
        $database = config('database.connections.sqlite.database');
        $fixture = getenv('FM_IQ_FIXTURE_DB');
        $password = getenv('FM_IQ_FIXTURE_PASSWORD');

        if (! app()->environment('local', 'testing') || config('database.default') !== 'sqlite'
            || ! is_string($database) || ! is_string($fixture) || $database !== $fixture
            || (! str_starts_with($fixture, sys_get_temp_dir()) && ! str_starts_with($fixture, '/tmp/'))
            || ! is_string($password) || strlen($password) < 12) {
            throw new LogicException('Use an isolated temporary SQLite database and a synthetic fixture password.');
        }

        DB::transaction(function () use ($password): void {
            $admin = Role::query()->firstOrCreate(['name' => 'admin']);
            $billing = Permission::query()->firstOrCreate(['slug' => 'billing-subscription-manage']);
            $admin->permissions()->syncWithoutDetaching([$billing->id]);
            foreach ([
                'iq-merchant@example.test' => ['IQ Merchant', 'admin'],
                'iq-publisher@example.test' => ['IQ Publisher', 'super-admin'],
            ] as $email => [$name, $role]) {
                if (User::query()->where('email', $email)->exists()) {
                    continue;
                }

                $tenant = Tenant::query()->create(['tenant_name' => $name]);
                $user = User::query()->create([
                    'tenant_id' => $tenant->id,
                    'email' => $email,
                    'name' => $name,
                    'email_verified_at' => now(),
                    'password' => Hash::make($password),
                ]);
                $user->roles()->attach(Role::query()->firstOrCreate(['name' => $role]));
            }

            CommercialCatalogProduct::query()->firstOrCreate(['slug' => 'foomake-referrals'], [
                'name' => 'Foomake Referrals',
                'description' => 'Referral programs for WooCommerce.',
                'visibility' => 'coming_soon',
                'images' => [],
                'features' => ['Referral links', 'Store credit and coupons'],
                'editions' => [],
            ]);
        });
    }
}
