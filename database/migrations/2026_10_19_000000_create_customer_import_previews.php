<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_import_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('source_name', 180);
            $table->string('source_type', 8);
            $table->string('storage_path', 100)->unique();
            $table->char('source_checksum', 64)->index();
            $table->string('policy_version', 50)->index();
            $table->string('status', 20);
            $table->string('sheet_name', 50)->nullable();
            $table->unsignedInteger('header_row')->nullable();
            $table->char('manifest_hash', 64);
            $table->jsonb('summary');
            $table->string('error_code', 50)->nullable();
            $table->timestamps();
            $table->index(['created_at', 'id']);
        });

        Schema::create('customer_import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('batch_id')->constrained('customer_import_batches')->restrictOnDelete();
            $table->unsignedInteger('source_row');
            $table->string('category', 20);
            $table->string('legacy_customer_id', 50)->nullable()->index();
            $table->char('fingerprint', 64)->index();
            $table->text('source_values');
            $table->text('source_types');
            $table->text('normalized_values');
            $table->jsonb('issues');
            $table->timestamps();
            $table->unique(['batch_id', 'source_row']);
            $table->index(['batch_id', 'category', 'source_row']);
        });

        DB::statement("ALTER TABLE customer_import_batches ADD CONSTRAINT customer_import_batches_status_check CHECK (status IN ('PREVIEWED', 'FAILED'))");
        DB::statement("ALTER TABLE customer_import_batches ADD CONSTRAINT customer_import_batches_type_check CHECK (source_type IN ('csv', 'xlsx'))");
        DB::statement("ALTER TABLE customer_import_rows ADD CONSTRAINT customer_import_rows_category_check CHECK (category IN ('READY', 'DEFERRED', 'CONFLICT', 'IDENTICAL_RETRY'))");
        DB::statement('ALTER TABLE customer_import_rows ADD CONSTRAINT customer_import_rows_number_check CHECK (source_row > 0)');
    }

    public function down(): void
    {
        if (Schema::hasTable('customer_import_batches') && DB::table('customer_import_batches')->exists()) {
            throw new RuntimeException('Customer preview audit evidence exists. Use a reviewed forward migration or backup plan instead of dropping it.');
        }

        Schema::dropIfExists('customer_import_rows');
        Schema::dropIfExists('customer_import_batches');
    }
};
