<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per requested import of an upload; its id is the run_id of the rows it writes to
        // customer_import_results. The import itself runs on the queue.
        Schema::create('customer_import_tasks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('batch_id')->constrained('customer_import_batches')->restrictOnDelete();
            $table->string('status', 20);
            $table->unsignedInteger('total_rows');
            $table->json('counts')->nullable();
            $table->text('error')->nullable();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['batch_id', 'created_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE customer_import_tasks ADD CONSTRAINT customer_import_tasks_status_check CHECK (status IN ('QUEUED', 'RUNNING', 'FINISHED', 'FAILED'))");
            // At most one import of an upload can be waiting or running at a time.
            DB::statement("CREATE UNIQUE INDEX customer_import_tasks_one_active_per_batch ON customer_import_tasks (batch_id) WHERE status IN ('QUEUED', 'RUNNING')");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_import_tasks');
    }
};
