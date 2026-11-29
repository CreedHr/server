<?php

namespace Database\Seeders;

use App\Models\User;
use Database\Seeders\Concerns\GeneratesRecruitmentCodes;
use Illuminate\Database\Seeder;

class NormalizeRecruitmentCodesSeeder extends Seeder
{
    use GeneratesRecruitmentCodes;

    public function run(): void
    {
        $companies = User::query()->where('type', 'company')->get();

        foreach ($companies as $company) {
            $this->normalizeLegacyRecruitmentCodes($company->id);
            $this->command->info("Normalized recruitment codes for company: {$company->name} (ID {$company->id})");
        }
    }
}
