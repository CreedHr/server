<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use Modules\Recruitment\Models\CampusDrive;
use Modules\Recruitment\Models\College;
use Modules\Recruitment\Models\HiringPipeline;
use Modules\Recruitment\Models\PipelineStage;

class CampusHiringSeeder extends Seeder
{
    /**
     * Campus hiring lifecycle stages (maps to the requested status flow).
     * stage_type drives the coarse ApplicationStatus.
     *
     * @var array<int, array<string, mixed>>
     */
    private const CAMPUS_STAGES = [
        ['name' => 'Pending', 'stage_type' => 'applied', 'color' => '#64748b'],
        ['name' => 'Shortlisted', 'stage_type' => 'screening', 'color' => '#8b5cf6'],
        ['name' => 'Interview Round 1', 'stage_type' => 'interview', 'color' => '#0ea5e9', 'is_mandatory' => true],
        ['name' => 'Interview Round 2', 'stage_type' => 'interview', 'color' => '#06b6d4'],
        ['name' => 'Final Round', 'stage_type' => 'interview', 'color' => '#14b8a6'],
        ['name' => 'Selected', 'stage_type' => 'custom', 'color' => '#22c55e'],
        ['name' => 'Offer Sent', 'stage_type' => 'offer', 'color' => '#f59e0b'],
        ['name' => 'Offer Accepted', 'stage_type' => 'offer', 'color' => '#f97316'],
        ['name' => 'Joining Confirmed', 'stage_type' => 'custom', 'color' => '#3b82f6'],
        ['name' => 'Joined', 'stage_type' => 'hired', 'color' => '#10b981', 'is_terminal' => true],
        ['name' => 'Rejected', 'stage_type' => 'rejected', 'color' => '#ef4444', 'is_terminal' => true],
    ];

    private const DEMO_COLLEGES = [
        ['name' => 'Indian Institute of Technology, Delhi', 'tier' => 'A', 'country' => 'India', 'state' => 'Delhi', 'zone' => 'North', 'hq_name' => 'North HQ - Delhi', 'city' => 'New Delhi'],
        ['name' => 'College of Engineering, Pune', 'tier' => 'A', 'country' => 'India', 'state' => 'Maharashtra', 'zone' => 'West', 'hq_name' => 'West HQ - Mumbai', 'city' => 'Pune'],
        ['name' => 'Anna University', 'tier' => 'B', 'country' => 'India', 'state' => 'Tamil Nadu', 'zone' => 'South', 'hq_name' => 'South HQ - Chennai', 'city' => 'Chennai'],
        ['name' => 'Jadavpur University', 'tier' => 'B', 'country' => 'India', 'state' => 'West Bengal', 'zone' => 'East', 'hq_name' => 'East HQ - Kolkata', 'city' => 'Kolkata'],
        ['name' => 'IIIT Hyderabad', 'tier' => 'A', 'country' => 'India', 'state' => 'Telangana', 'zone' => 'South', 'hq_name' => 'South HQ - Chennai', 'city' => 'Hyderabad'],
    ];

    public function run(): void
    {
        $companies = User::query()->where('type', 'company')->get();

        if ($companies->isEmpty()) {
            $this->command->warn('No company users found. Run DefaultCompanySeeder first.');

            return;
        }

        foreach ($companies as $company) {
            $pipeline = $this->ensureCampusPipeline($company->id);
            $colleges = $this->ensureColleges($company->id);
            $this->ensureDrives($company->id, $pipeline, $colleges);
        }

        $this->command->info('Campus hiring seed data created (pipeline, colleges, drives).');
    }

    private function ensureCampusPipeline(int $companyId): HiringPipeline
    {
        $pipeline = HiringPipeline::withTrashed()
            ->where('company_id', $companyId)
            ->where('name', 'Campus Hiring')
            ->first();

        if (! $pipeline) {
            $pipeline = HiringPipeline::create([
                'company_id' => $companyId,
                'name' => 'Campus Hiring',
                'description' => 'Campus recruitment drive workflow',
                'is_default' => false,
                'is_active' => true,
                'created_by' => $companyId,
            ]);
        }

        if ($pipeline->stages()->count() === 0) {
            foreach (self::CAMPUS_STAGES as $index => $stage) {
                PipelineStage::create([
                    'company_id' => $companyId,
                    'pipeline_id' => $pipeline->id,
                    'name' => $stage['name'],
                    'slug' => Str::slug($stage['name']),
                    'stage_type' => $stage['stage_type'],
                    'sort_order' => $index + 1,
                    'color' => $stage['color'],
                    'is_mandatory' => $stage['is_mandatory'] ?? false,
                    'is_terminal' => $stage['is_terminal'] ?? false,
                    'created_by' => $companyId,
                ]);
            }
        }

        return $pipeline->fresh('stages');
    }

    /** @return \Illuminate\Support\Collection<int, College> */
    private function ensureColleges(int $companyId)
    {
        return collect(self::DEMO_COLLEGES)->map(function (array $data, int $index) use ($companyId) {
            return College::firstOrCreate(
                ['company_id' => $companyId, 'name' => $data['name']],
                array_merge($data, [
                    'company_id' => $companyId,
                    'code' => 'CLG-'.$companyId.'-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                    'college_type' => 'university',
                    'is_active' => true,
                    'created_by' => $companyId,
                ])
            );
        });
    }

    private function ensureDrives(int $companyId, HiringPipeline $pipeline, $colleges): void
    {
        $samples = [
            [
                'title' => 'Graduate Engineer Trainee Drive 2026',
                'campus_type' => 'offline',
                'hiring_type' => 'trainee',
                'college' => $colleges->get(0),
            ],
            [
                'title' => 'Summer Internship Hiring 2026',
                'campus_type' => 'online',
                'hiring_type' => 'internship',
                'college' => $colleges->get(1),
            ],
        ];

        foreach ($samples as $index => $sample) {
            $college = $sample['college'];

            if (! $college) {
                continue;
            }

            CampusDrive::firstOrCreate(
                ['company_id' => $companyId, 'title' => $sample['title']],
                [
                    'company_id' => $companyId,
                    'college_id' => $college->id,
                    'pipeline_id' => $pipeline->id,
                    'drive_code' => 'DRV-'.$companyId.'-'.str_pad((string) ($index + 1), 4, '0', STR_PAD_LEFT),
                    'campus_type' => $sample['campus_type'],
                    'hiring_type' => $sample['hiring_type'],
                    'description' => 'Campus recruitment drive at '.$college->name,
                    'eligibility_criteria' => 'B.Tech / B.E. 2026 batch, 60%+ aggregate, no active backlogs.',
                    'registration_start_date' => now()->subDays(5)->toDateString(),
                    'registration_end_date' => now()->addDays(25)->toDateString(),
                    'drive_date' => now()->addDays(30)->toDateString(),
                    'venue' => $college->city.' Campus',
                    'coordinator_name' => 'Placement Cell',
                    'coordinator_email' => 'placements@'.Str::slug($college->name).'.edu',
                    'coordinator_mobile' => '+91 90000 0000'.$index,
                    'public_token' => Str::random(40),
                    'status' => 'registration_open',
                    'country' => $college->country,
                    'state' => $college->state,
                    'zone' => $college->zone,
                    'city' => $college->city,
                    'created_by' => $companyId,
                ]
            );
        }
    }
}
