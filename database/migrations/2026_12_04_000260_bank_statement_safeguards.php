<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bank statement safeguards (security review of the bank reconciliation):
 * - each imported file's SHA-256, so the very same file is not imported twice and an import can be traced to
 *   the file it came from;
 * - recording a statement line as a customer's bank payment goes through the approval of the other administrator
 *   at or above the approval threshold, like a large refund or reversal: a new approval kind, and the line the
 *   request is for, held for one request at a time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_statement_imports', function (Blueprint $table) {
            // Nullable: imports made before this column have no hash to give.
            $table->char('sha256', 64)->nullable()->unique();
        });

        Schema::table('approval_requests', function (Blueprint $table) {
            $table->foreignId('bank_statement_line_id')->nullable()->constrained('bank_statement_lines')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE approval_requests DROP CONSTRAINT approval_requests_kind_check');
        DB::statement("ALTER TABLE approval_requests ADD CONSTRAINT approval_requests_kind_check CHECK (kind IN ('WRITE_OFF', 'REFUND', 'REVERSAL', 'TRANSFER', 'BANK_PAYMENT'))");
        // One request waiting per statement line: two would record the same money twice.
        DB::statement("CREATE UNIQUE INDEX approval_requests_one_pending_per_bank_line ON approval_requests (bank_statement_line_id) WHERE status = 'PENDING' AND bank_statement_line_id IS NOT NULL");
        DB::statement("ALTER TABLE approval_requests ADD CONSTRAINT approval_requests_bank_line_check CHECK ((kind = 'BANK_PAYMENT') = (bank_statement_line_id IS NOT NULL))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE approval_requests DROP CONSTRAINT approval_requests_bank_line_check');
        DB::statement('DROP INDEX approval_requests_one_pending_per_bank_line');
        DB::table('approval_requests')->where('kind', 'BANK_PAYMENT')->delete();
        DB::statement('ALTER TABLE approval_requests DROP CONSTRAINT approval_requests_kind_check');
        DB::statement("ALTER TABLE approval_requests ADD CONSTRAINT approval_requests_kind_check CHECK (kind IN ('WRITE_OFF', 'REFUND', 'REVERSAL', 'TRANSFER'))");
        Schema::table('approval_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bank_statement_line_id');
        });
        Schema::table('bank_statement_imports', function (Blueprint $table) {
            $table->dropUnique(['sha256']);
            $table->dropColumn('sha256');
        });
    }
};
