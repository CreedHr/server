<?php

namespace Modules\Recruitment\Database\Migrations\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

trait BackfillsCompanyId
{
    /**
     * Convert an enum `status` column to a free-form VARCHAR(50) NOT NULL DEFAULT $default.
     * Works on MySQL (MODIFY) and Postgres (drop enum CHECK constraint, then ALTER TYPE).
     */
    protected function convertStatusToString(string $table, string $default = 'Draft'): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE {$table} MODIFY COLUMN status VARCHAR(50) NOT NULL DEFAULT '{$default}'");
        } elseif ($driver === 'pgsql') {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$table}_status_check");
            DB::statement("ALTER TABLE {$table} ALTER COLUMN status TYPE VARCHAR(50)");
            DB::statement("ALTER TABLE {$table} ALTER COLUMN status SET DEFAULT '{$default}'");
            DB::statement("ALTER TABLE {$table} ALTER COLUMN status SET NOT NULL");
        }
    }

    protected function resolveCompanyId(?int $userId): ?int
    {
        if (! $userId) {
            return null;
        }

        $user = DB::table('users')->where('id', $userId)->first(['id', 'type', 'created_by']);

        if (! $user) {
            return null;
        }

        if ($user->type === 'company') {
            return (int) $user->id;
        }

        return $this->resolveCompanyId($user->created_by ? (int) $user->created_by : null);
    }

    protected function backfillCompanyId(string $table): void
    {
        if (! Schema::hasColumn($table, 'company_id')) {
            return;
        }

        DB::table($table)
            ->whereNull('company_id')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($table) {
                foreach ($rows as $row) {
                    if (! isset($row->created_by)) {
                        continue;
                    }

                    $companyId = $this->resolveCompanyId((int) $row->created_by);

                    if ($companyId) {
                        DB::table($table)->where('id', $row->id)->update(['company_id' => $companyId]);
                    }
                }
            });
    }
}
