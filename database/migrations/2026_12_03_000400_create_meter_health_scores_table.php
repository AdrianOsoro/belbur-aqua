<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // meter-health's score for each installed meter (belbur-aqua-rust): 0–100, higher means replace sooner,
        // with its reasons in plain English. Replaced as a whole on each run (meters:health); shown on Water network
        // → Meters to replace first. The zone is the one the meter was compared with on that run.
        Schema::create('meter_health_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meter_installation_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('connection_id')->constrained()->cascadeOnDelete();
            $table->foreignId('meter_id')->constrained()->cascadeOnDelete();
            $table->string('zone', 100)->nullable();
            $table->unsignedInteger('rank');
            $table->unsignedSmallInteger('score');
            $table->string('band', 15);
            $table->jsonb('reasons');
            $table->unsignedSmallInteger('months_of_bills');
            $table->date('history_from')->nullable();
            $table->date('history_to')->nullable();
            $table->decimal('age_years', 4, 1);
            $table->timestampTz('assessed_at');

            $table->index('rank');
            $table->index(['zone', 'band']);
        });
        DB::statement('ALTER TABLE meter_health_scores ADD CONSTRAINT meter_health_scores_score_check CHECK (score BETWEEN 0 AND 100)');
        DB::statement("ALTER TABLE meter_health_scores ADD CONSTRAINT meter_health_scores_band_check CHECK (band IN ('replace_first', 'plan', 'watch', 'none'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('meter_health_scores');
    }
};
