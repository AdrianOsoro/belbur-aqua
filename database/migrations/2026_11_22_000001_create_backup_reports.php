<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the backup tool reports after each run (deploy/backup today, a Rust tool later).
        // The app never makes or restores backups itself; it only shows whether they are happening.
        Schema::create('backup_reports', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->string('status', 10);
            $table->string('source', 40);
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at');
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('location', 500)->nullable();
            $table->text('detail')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['kind', 'status', 'finished_at']);
        });
        DB::statement("ALTER TABLE backup_reports ADD CONSTRAINT backup_reports_kind_check CHECK (kind IN ('BACKUP', 'RESTORE_CHECK'))");
        DB::statement("ALTER TABLE backup_reports ADD CONSTRAINT backup_reports_status_check CHECK (status IN ('OK', 'FAILED'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_reports');
    }
};
