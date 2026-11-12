<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Jobs: field work and customer service requests (a leak, no water, a meter to check, a
        // disconnection to carry out). Shown as "Jobs"; the table is not called jobs because Laravel's
        // queue uses that name.
        Schema::create('work_orders', function (Blueprint $table) {
            $table->id();
            $table->string('type', 30);
            $table->string('status', 15)->default('OPEN');
            $table->string('priority', 10)->default('NORMAL');
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('connection_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('zone', 100)->nullable();
            $table->foreign('zone')->references('name')->on('zones')->cascadeOnUpdate()->restrictOnDelete();
            // Who will do it: a staff member or an outside plumber, as written.
            $table->string('assignee', 100)->nullable();
            $table->date('due_on')->nullable();
            // What raised it, for jobs created by the app (e.g. "reconnection:12", "missed-reading:40").
            $table->string('source', 60)->nullable();
            $table->text('outcome')->nullable();
            $table->string('photo_path')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['status', 'priority', 'due_on']);
            $table->index(['customer_id', 'status']);
            $table->index(['connection_id', 'type', 'status']);
        });
        DB::statement("ALTER TABLE work_orders ADD CONSTRAINT work_orders_status_check CHECK (status IN ('OPEN', 'IN_PROGRESS', 'DONE', 'CANCELLED'))");
        DB::statement("ALTER TABLE work_orders ADD CONSTRAINT work_orders_priority_check CHECK (priority IN ('LOW', 'NORMAL', 'URGENT'))");
        // An automatically raised job is raised once while it is open.
        DB::statement("CREATE UNIQUE INDEX work_orders_open_source ON work_orders (source) WHERE source IS NOT NULL AND status IN ('OPEN', 'IN_PROGRESS')");
    }

    public function down(): void
    {
        Schema::dropIfExists('work_orders');
    }
};
