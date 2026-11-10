<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_import_batches', function (Blueprint $table): void {
            $table->char('financial_manifest_hash', 64)->nullable()->after('manifest_hash');
            $table->jsonb('financial_summary')->nullable()->after('summary');
        });

        Schema::create('customer_import_financial_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('batch_id')->constrained('customer_import_batches')->restrictOnDelete();
            $table->string('source_sheet', 50);
            $table->unsignedInteger('source_row');
            $table->string('review_status', 24)->default('REVIEW_REQUIRED');
            $table->char('fingerprint', 64);
            $table->text('source_values');
            $table->text('source_types');
            $table->text('normalized_values');
            $table->jsonb('issues');
            $table->timestampsTz();
            $table->unique(['batch_id', 'source_sheet', 'source_row'], 'customer_import_financial_rows_source_unique');
            $table->index(['batch_id', 'review_status', 'source_sheet', 'source_row'], 'customer_import_financial_rows_review_idx');
        });

        Schema::create('customer_import_financial_row_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('financial_row_id')->constrained('customer_import_financial_rows')->restrictOnDelete();
            $table->unsignedInteger('revision_number');
            $table->foreignId('edited_by')->constrained('users')->restrictOnDelete();
            $table->string('reason', 1000);
            $table->text('proposed_values');
            $table->text('proposed_types');
            $table->char('revision_hash', 64);
            $table->timestampsTz();
            $table->unique(['financial_row_id', 'revision_number'], 'customer_import_financial_row_revisions_number_unique');
        });

        DB::statement("ALTER TABLE customer_import_financial_rows ADD CONSTRAINT customer_import_financial_rows_status_check CHECK (review_status IN ('REVIEW_REQUIRED', 'READY_FOR_REVIEW'))");
        DB::statement('ALTER TABLE customer_import_financial_rows ADD CONSTRAINT customer_import_financial_rows_number_check CHECK (source_row > 0)');
        DB::statement('ALTER TABLE customer_import_financial_row_revisions ADD CONSTRAINT customer_import_financial_row_revisions_number_check CHECK (revision_number > 0)');
    }

    public function down(): void
    {
        if ((Schema::hasTable('customer_import_financial_row_revisions') && DB::table('customer_import_financial_row_revisions')->exists())
            || (Schema::hasTable('customer_import_financial_rows') && DB::table('customer_import_financial_rows')->exists())
            || (Schema::hasTable('customer_import_batches') && DB::table('customer_import_batches')->whereNotNull('financial_manifest_hash')->exists())) {
            throw new RuntimeException('Financial worksheet preview evidence exists. Preserve it and use a reviewed forward migration.');
        }

        Schema::dropIfExists('customer_import_financial_row_revisions');
        Schema::dropIfExists('customer_import_financial_rows');
        Schema::table('customer_import_batches', function (Blueprint $table): void {
            $table->dropColumn(['financial_manifest_hash', 'financial_summary']);
        });
    }
};
