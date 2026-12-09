<?php

use App\Support\LandingDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Replace the generic landing-page content that shipped with the old template ("Simplify HR Management
 * Effortlessly", placeholder team, sample testimonials, US contact details) with Career Creed's India content.
 * Only rows the super admin never edited are changed: an edited hero title means the content is theirs.
 */
return new class extends Migration
{
    /** hero titles of content nobody edited: the old template, and the first Career Creed draft */
    private const OLD_HEROES = ['Simplify HR Management Effortlessly', 'HR that runs itself, built for Indian teams'];

    public function up(): void
    {
        if (! Schema::hasTable('landing_page_settings')) {
            return;
        }
        foreach (DB::table('landing_page_settings')->get() as $row) {
            $config = json_decode((string) $row->config_sections, true) ?: [];
            $hero = collect($config['sections'] ?? [])->firstWhere('key', 'hero');
            if (! in_array($hero['title'] ?? null, self::OLD_HEROES, true)) {
                continue;   // edited by the super admin: keep it
            }
            $update = ['config_sections' => json_encode(LandingDefaults::config()), 'updated_at' => now()];
            if (in_array($row->contact_phone, ['+1 (555) 123-4567', ''], true)) {
                $update['contact_phone'] = '';
            }
            if (in_array($row->contact_address, ['San Francisco, CA', ''], true)) {
                $update['contact_address'] = '';
            }
            if (in_array($row->company_name, ['CareerCreedHRMS', '', null], true)) {
                $update['company_name'] = 'Career Creed HRMS';
            }
            DB::table('landing_page_settings')->where('id', $row->id)->update($update);
        }
    }

    public function down(): void
    {
        // content change only; nothing to undo structurally
    }
};
