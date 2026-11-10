<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per source row per import run: what happened and which records it produced.
        Schema::create('customer_import_results', function (Blueprint $table) {
            $table->id();
            $table->uuid('run_id')->index();
            $table->foreignUuid('batch_id')->constrained('customer_import_batches')->restrictOnDelete();
            $table->unsignedInteger('source_row');
            $table->string('legacy_customer_id', 50)->nullable();
            $table->string('outcome', 20);
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('connection_id')->nullable()->constrained()->nullOnDelete();
            $table->json('messages');
            $table->foreignId('imported_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['batch_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_import_results');
    }
};
