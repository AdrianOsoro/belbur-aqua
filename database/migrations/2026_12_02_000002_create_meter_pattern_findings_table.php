<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What meter-patterns (belbur-aqua-rust) found in meters' billing histories: swapped digits, sustained
        // drops, steady climbs. Replaced as a whole on each run (meters:find-patterns); the data health page
        // shows them (App\Health\Checks\Issues\MeterPatterns).
        Schema::create('meter_pattern_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meter_installation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('connection_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->date('billing_period');
            $table->text('detail');
            $table->jsonb('evidence');
            $table->timestampTz('found_at');

            $table->unique(['meter_installation_id', 'kind']);
        });
        DB::statement("ALTER TABLE meter_pattern_findings ADD CONSTRAINT meter_pattern_findings_kind_check CHECK (kind IN ('swapped_digits', 'sustained_drop', 'steady_climb'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('meter_pattern_findings');
    }
};
