<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per scan of every data health check (nightly or on request).
        Schema::create('data_health_runs', function (Blueprint $table) {
            $table->id();
            $table->string('status', 20);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['status', 'id']);
        });

        // Per check per scan: the full count and how long it took (or why it failed).
        Schema::create('data_health_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('data_health_runs')->cascadeOnDelete();
            $table->string('check_key', 60);
            $table->unsignedInteger('finding_count')->default(0);
            $table->unsignedInteger('new_count')->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->text('error')->nullable();

            $table->unique(['run_id', 'check_key']);
        });

        // The findings of a scan, capped per check (config data-health.stored_findings_per_check).
        Schema::create('data_health_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('data_health_runs')->cascadeOnDelete();
            $table->string('check_key', 60);
            $table->string('record_id', 64);
            $table->string('reference')->nullable();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('customer_name')->nullable();
            $table->unsignedBigInteger('reading_id')->nullable();
            $table->text('details')->nullable();
            $table->text('expected')->nullable();
            $table->text('actual')->nullable();
            // When this record was first found by an unbroken series of scans.
            $table->timestamp('first_seen_at');

            $table->unique(['run_id', 'check_key', 'record_id']);
            $table->index(['check_key', 'record_id']);
        });

        // An administrator's decision that a data issue is acceptable, kept across scans.
        Schema::create('data_health_acknowledgements', function (Blueprint $table) {
            $table->id();
            $table->string('check_key', 60);
            $table->string('record_id', 64);
            $table->text('reason');
            $table->foreignId('acknowledged_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['check_key', 'record_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE data_health_runs ADD CONSTRAINT data_health_runs_status_check CHECK (status IN ('QUEUED', 'RUNNING', 'FINISHED', 'FAILED'))");
            // One scan waiting or running at a time.
            DB::statement("CREATE UNIQUE INDEX data_health_runs_one_active ON data_health_runs ((true)) WHERE status IN ('QUEUED', 'RUNNING')");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('data_health_acknowledgements');
        Schema::dropIfExists('data_health_findings');
        Schema::dropIfExists('data_health_results');
        Schema::dropIfExists('data_health_runs');
    }
};
