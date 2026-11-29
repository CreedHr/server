<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RecruitmentPermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            ['name' => 'access-recruitment-module', 'module' => 'recruitment', 'label' => 'Access Recruitment Module', 'description' => 'Can access enterprise recruitment module'],
            ['name' => 'recruitment.view', 'module' => 'recruitment', 'label' => 'View Recruitment', 'description' => 'View recruitment data and applications'],
            ['name' => 'recruitment.create', 'module' => 'recruitment', 'label' => 'Create Recruitment Records', 'description' => 'Create requisitions, jobs, candidates, and applications'],
            ['name' => 'recruitment.edit', 'module' => 'recruitment', 'label' => 'Edit Recruitment Records', 'description' => 'Edit recruitment records and workflow steps'],
            ['name' => 'recruitment.delete', 'module' => 'recruitment', 'label' => 'Delete Recruitment Records', 'description' => 'Delete recruitment records'],
            ['name' => 'recruitment.manage_pipeline', 'module' => 'recruitment', 'label' => 'Manage Hiring Pipeline', 'description' => 'Configure and move candidates through hiring pipelines'],
            ['name' => 'recruitment.schedule_interview', 'module' => 'recruitment', 'label' => 'Schedule Interviews', 'description' => 'Schedule and manage interviews'],
            ['name' => 'recruitment.manage_offer', 'module' => 'recruitment', 'label' => 'Manage Offers', 'description' => 'Create, approve, and release offers'],
            ['name' => 'recruitment.analytics', 'module' => 'recruitment', 'label' => 'Recruitment Analytics', 'description' => 'View recruitment dashboards and reports'],
            ['name' => 'recruitment.vendor_management', 'module' => 'recruitment', 'label' => 'Vendor Management', 'description' => 'Manage recruitment vendors and agencies'],
            ['name' => 'recruitment.manage_campus', 'module' => 'recruitment', 'label' => 'Manage Campus Hiring', 'description' => 'Manage colleges and campus hiring drives'],
            ['name' => 'recruitment.convert_employee', 'module' => 'recruitment', 'label' => 'Convert Candidate to Employee', 'description' => 'Convert a joined candidate into an employee'],
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(
                ['name' => $permission['name'], 'guard_name' => 'web'],
                $permission
            );
        }

        $companyRole = Role::where('name', 'company')->first();
        if ($companyRole) {
            $companyRole->givePermissionTo(collect($permissions)->pluck('name')->all());
        }
    }
}
