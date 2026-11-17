<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Large write-offs, refunds and payment reversals or moves wait for the other administrator to approve them
 * (owner, 17 Nov 2026): one person can no longer quietly remove a large debt or send money out alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_requests', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->foreignId('customer_id')->constrained();
            $table->foreignId('payment_id')->nullable()->constrained();
            $table->decimal('amount', 14, 2);
            $table->jsonb('payload');
            $table->text('reason');
            $table->foreignId('requested_by')->constrained('users');
            $table->string('status', 20)->default('PENDING');
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->timestampTz('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->text('result')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'id']);
            $table->index('customer_id');
        });
        DB::statement("ALTER TABLE approval_requests ADD CONSTRAINT approval_requests_kind_check CHECK (kind IN ('WRITE_OFF', 'REFUND', 'REVERSAL', 'TRANSFER'))");
        DB::statement("ALTER TABLE approval_requests ADD CONSTRAINT approval_requests_status_check CHECK (status IN ('PENDING', 'APPROVED', 'REJECTED', 'CANCELLED', 'FAILED'))");
        DB::statement('ALTER TABLE approval_requests ADD CONSTRAINT approval_requests_amount_check CHECK (amount > 0)');
        // One request waiting per payment: a second would reverse or move it twice.
        DB::statement("CREATE UNIQUE INDEX approval_requests_one_pending_per_payment ON approval_requests (payment_id) WHERE status = 'PENDING' AND payment_id IS NOT NULL");
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_requests');
    }
};
