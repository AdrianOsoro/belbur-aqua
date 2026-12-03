<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What audit-patterns (belbur-aqua-rust) found in what staff did through the app: patterns worth a look, by
        // person. Replaced as a whole on each run (audit:find-patterns); the data health page shows them to
        // administrators (App\Health\Checks\Issues\StaffPatterns). The month is part of the finding's identity, so
        // "Marked as OK" holds for that month and the pattern is looked at again the next month if it is still there.
        Schema::create('staff_pattern_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 30);
            $table->date('month');
            $table->text('detail');
            $table->jsonb('reasons');
            $table->decimal('money', 14, 2);
            $table->integer('events');
            $table->jsonb('evidence');
            $table->timestampTz('found_at');

            $table->unique(['user_id', 'kind']);
        });
        DB::statement("ALTER TABLE staff_pattern_findings ADD CONSTRAINT staff_pattern_findings_kind_check CHECK (kind IN ('many_downward_corrections', 'many_credits', 'just_under_threshold', 'split_under_threshold', 'month_end_credits', 'quick_reversals', 'after_hours'))");
        DB::statement('ALTER TABLE staff_pattern_findings ADD CONSTRAINT staff_pattern_findings_money_check CHECK (money >= 0)');
        DB::statement('ALTER TABLE staff_pattern_findings ADD CONSTRAINT staff_pattern_findings_events_check CHECK (events > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_pattern_findings');
    }
};
