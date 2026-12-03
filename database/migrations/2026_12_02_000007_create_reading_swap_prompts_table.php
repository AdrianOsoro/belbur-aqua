<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each time a reading screen asked "did you mean 1245?" (belbur-rules' likely_swap) and what the agent then
        // saved: the suggestion (corrected), what they had typed (kept), or something else (changed). To see whether
        // the question helps: how often agents correct a reading after it, and how often they confirm their own.
        Schema::create('reading_swap_prompts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('connection_id')->constrained()->cascadeOnDelete();
            $table->foreignId('meter_installation_id')->constrained()->cascadeOnDelete();
            $table->string('source', 10); // online (the reading screen with signal) or offline (kept on the phone)
            $table->decimal('typed', 12, 4);
            $table->decimal('suggested', 12, 4);
            $table->decimal('saved', 12, 4);
            $table->string('outcome', 10);
            $table->foreignId('meter_reading_id')->nullable()->constrained()->nullOnDelete();
            // One per reading kept on a phone (a resend is not a second prompt).
            $table->foreignId('offline_reading_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->timestampTz('created_at');
            $table->index('created_at');
        });
        DB::statement("ALTER TABLE reading_swap_prompts ADD CONSTRAINT reading_swap_prompts_source_check CHECK (source IN ('online', 'offline'))");
        DB::statement("ALTER TABLE reading_swap_prompts ADD CONSTRAINT reading_swap_prompts_outcome_check CHECK (outcome IN ('corrected', 'kept', 'changed'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('reading_swap_prompts');
    }
};
