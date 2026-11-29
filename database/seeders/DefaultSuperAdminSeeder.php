<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\Plan;
use App\Models\Setting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Carbon\Carbon;

class DefaultSuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        if (! isSaas()) {
            $this->command?->info('Skipping super admin seeding (self-hosted / non-SaaS mode).');

            return;
        }

        // Create Super Admin User
        $superAdmin = User::firstOrCreate(
            ['email' => 'superadmin@example.com'],
            [
                'name' => 'Super Admin',
                'email_verified_at' => now(),
                'password' => Hash::make('password'),
                'type' => 'superadmin',
                'lang' => 'en',
            ]
        );

        // Assign super admin role
        $superAdminRole = \Spatie\Permission\Models\Role::firstOrCreate(
            ['name' => 'superadmin', 'guard_name' => 'web'],
            ['label' => 'Super Admin', 'description' => 'Super Admin has full access to all features']
        );

        if (! $superAdmin->hasRole('superadmin')) {
            $superAdmin->assignRole($superAdminRole);
        }

        // Create default settings for superadmin if not exists
        if (! Setting::where('user_id', $superAdmin->id)->exists()) {
            createDefaultSettings($superAdmin->id);
        } else {
            applyDefaultBrandSettings($superAdmin->id);
        }

        $this->command?->info('Super admin ready: superadmin@example.com / password');
    }
}
