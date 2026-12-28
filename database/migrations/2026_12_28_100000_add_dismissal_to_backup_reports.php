<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A failed backup or restore check an administrator has looked into: its alert stops, the report stays.
        Schema::table('backup_reports', function (Blueprint $table) {
            $table->timestampTz('dismissed_at')->nullable();
            $table->foreignId('dismissed_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('backup_reports', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dismissed_by');
            $table->dropColumn('dismissed_at');
        });
    }
};
