<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Server errors, one row per kind of error (same class, file and line), so staff see that something broke
// without reading log files on the server. See App\Support\SystemHealth.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('error_reports', function (Blueprint $table) {
            $table->id();
            $table->string('fingerprint', 64)->unique();
            $table->string('exception', 255);
            $table->text('message');
            $table->string('location', 255);
            $table->string('url', 500)->nullable();
            $table->unsignedInteger('occurrences')->default(1);
            $table->timestampTz('first_seen_at');
            $table->timestampTz('last_seen_at')->index();
            $table->timestampTz('resolved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('error_reports');
    }
};
