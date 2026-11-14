<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each run of an automation (App\Support\Automation): when, what it did, and whether it failed. Shown on
        // Settings → Automation; a failed or missing run comes up on the Today list.
        Schema::create('automation_runs', function (Blueprint $table) {
            $table->id();
            $table->string('automation', 60);
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->boolean('failed')->default(false);
            $table->string('summary', 500)->nullable();
            $table->index(['automation', 'started_at']);
        });

        // Maintenance done on a cycle (flush a tank, service a pump, check a zone's valves): a job is raised by itself
        // on each due date.
        Schema::create('recurring_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('type', 30);
            $table->string('title', 150);
            $table->text('description')->nullable();
            $table->string('zone', 100)->nullable();
            $table->string('assignee', 100)->nullable();
            $table->unsignedSmallInteger('every_days');
            $table->date('next_due_on');
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recurring_jobs');
        Schema::dropIfExists('automation_runs');
    }
};
