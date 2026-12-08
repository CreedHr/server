<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Organization Setup and Core Employee Master permissions for the seeded roles
 * (the migrations ran before the roles existed).
 */
class OrgSetupPermissionSeeder extends Seeder
{
    public function run(): void
    {
        \App\Api\OrgPermissions::sync();
        \App\Api\EmployeePermissions::sync();
        \App\Api\PayrollPermissions::sync();
    }
}
