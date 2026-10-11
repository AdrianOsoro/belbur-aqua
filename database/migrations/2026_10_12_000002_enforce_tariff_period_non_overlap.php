<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            // Keep the diagnostic and constraint installation atomic with respect to writers.
            DB::statement('LOCK TABLE tariff_schedules IN ACCESS EXCLUSIVE MODE');

            $overlap = DB::selectOne(<<<'SQL'
                SELECT first_schedule.id AS first_id, second_schedule.id AS second_id
                FROM tariff_schedules AS first_schedule
                JOIN tariff_schedules AS second_schedule
                  ON first_schedule.id < second_schedule.id
                 AND daterange(first_schedule.effective_from, first_schedule.effective_to, '[]')
                     && daterange(second_schedule.effective_from, second_schedule.effective_to, '[]')
                ORDER BY first_schedule.id, second_schedule.id
                LIMIT 1
                SQL);

            if ($overlap !== null) {
                throw new RuntimeException(
                    "Cannot enforce non-overlapping tariff periods: tariff schedules {$overlap->first_id} and {$overlap->second_id} overlap. "
                    .'Endpoints are inclusive and a NULL end date is unbounded. '
                    .'Resolve existing overlaps before rerunning this migration; no records have been changed.'
                );
            }

            DB::statement(<<<'SQL'
                ALTER TABLE tariff_schedules
                ADD CONSTRAINT tariff_schedules_period_non_overlap
                EXCLUDE USING gist (daterange(effective_from, effective_to, '[]') WITH &&)
                SQL);
        });
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE tariff_schedules DROP CONSTRAINT tariff_schedules_period_non_overlap');
    }
};
