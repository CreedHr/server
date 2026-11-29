<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * QA-DEFECTS.md fixes (Session 7) that need schema:
 *  - users.last_login_at (M3-B3), review_cycles.start_date/end_date (M9-B2),
 *    employee_goals.review_cycle_id (M9-B11), candidate_onboarding.progress (M8-B8),
 *    plans.modules = module groups a plan includes, null = all (M1-B3)
 *  - C3: FKs that silently cascaded/nulled child history are switched to RESTRICT.
 */
return new class extends Migration
{
    /** [child table, column, parent table] */
    private array $restrict = [
        ['meetings', 'type_id', 'meeting_types'],
        ['meeting_attendees', 'meeting_id', 'meetings'],
        ['meeting_minutes', 'meeting_id', 'meetings'],
        ['action_items', 'meeting_id', 'meetings'],
        ['employee_reviews', 'review_cycle_id', 'review_cycles'],
        ['employee_goals', 'goal_type_id', 'goal_types'],
        ['performance_indicators', 'category_id', 'performance_indicator_categories'],
        ['training_sessions', 'training_program_id', 'training_programs'],
        ['employee_trainings', 'training_program_id', 'training_programs'],
        ['employees', 'department_id', 'departments'],
        ['employees', 'branch_id', 'branches'],
    ];

    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            if (! Schema::hasColumn('users', 'last_login_at')) {
                $t->timestamp('last_login_at')->nullable();
            }
        });
        Schema::table('review_cycles', function (Blueprint $t) {
            if (! Schema::hasColumn('review_cycles', 'start_date')) {
                $t->date('start_date')->nullable();
                $t->date('end_date')->nullable();
            }
        });
        Schema::table('employee_goals', function (Blueprint $t) {
            if (! Schema::hasColumn('employee_goals', 'review_cycle_id')) {
                $t->foreignId('review_cycle_id')->nullable()->constrained('review_cycles')->restrictOnDelete();
            }
        });
        Schema::table('candidate_onboarding', function (Blueprint $t) {
            if (! Schema::hasColumn('candidate_onboarding', 'progress')) {
                $t->unsignedTinyInteger('progress')->default(0);
            }
        });
        Schema::table('plans', function (Blueprint $t) {
            if (! Schema::hasColumn('plans', 'modules')) {
                $t->json('modules')->nullable();
            }
        });

        foreach ($this->restrict as [$child, $column, $parent]) {
            $this->setRule($child, $column, $parent, 'RESTRICT');
        }
    }

    public function down(): void
    {
        foreach ($this->restrict as [$child, $column, $parent]) {
            $this->setRule($child, $column, $parent, in_array($child, ['employees'], true) ? 'SET NULL' : 'CASCADE');
        }
        Schema::table('employee_goals', fn (Blueprint $t) => $t->dropConstrainedForeignId('review_cycle_id'));
        Schema::table('plans', fn (Blueprint $t) => $t->dropColumn('modules'));
        Schema::table('candidate_onboarding', fn (Blueprint $t) => $t->dropColumn('progress'));
        Schema::table('review_cycles', fn (Blueprint $t) => $t->dropColumn(['start_date', 'end_date']));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('last_login_at'));
    }

    /** Re-create the FK on child.column with the given ON DELETE rule (constraint name looked up in pg). */
    private function setRule(string $child, string $column, string $parent, string $rule): void
    {
        $names = DB::select("
            select c.conname from pg_constraint c
            join pg_attribute a on a.attrelid = c.conrelid and a.attnum = c.conkey[1]
            where c.contype = 'f' and c.conrelid = ?::regclass and a.attname = ?
        ", [$child, $column]);
        foreach ($names as $n) {
            DB::statement("ALTER TABLE \"{$child}\" DROP CONSTRAINT \"{$n->conname}\"");
        }
        $name = "{$child}_{$column}_foreign";
        DB::statement("ALTER TABLE \"{$child}\" ADD CONSTRAINT \"{$name}\" FOREIGN KEY (\"{$column}\") REFERENCES \"{$parent}\"(id) ON DELETE {$rule}");
    }
};
