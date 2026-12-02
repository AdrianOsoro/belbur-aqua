<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each time a Rust tool in compare mode was run beside its PHP original (the statement reader, the import
        // normalizer): whether they agreed. System health counts them, to say when a tool is ready to switch to.
        Schema::create('rust_comparisons', function (Blueprint $table) {
            $table->id();
            $table->string('tool', 40);
            $table->boolean('agreed');
            $table->timestampTz('compared_at');

            $table->index(['tool', 'compared_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rust_comparisons');
    }
};
