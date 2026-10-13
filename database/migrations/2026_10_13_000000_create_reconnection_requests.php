<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reconnection_requests', function (Blueprint $table) {
            $table->id();
            $table->string('request_number')->unique();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('connection_id')->constrained()->restrictOnDelete();
            $table->foreignId('disconnection_event_id')->nullable()->constrained('connection_status_events')->restrictOnDelete();
            $table->uuid('operation_key')->unique();
            $table->string('request_payload_hash', 64);
            $table->index('customer_id');
            $table->decimal('fee_amount', 12, 2);
            $table->date('assessed_at');
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->string('status')->default('PENDING');
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('status_event_id')->nullable()->constrained('connection_status_events')->restrictOnDelete();
            $table->timestamps();
        });
        DB::statement("ALTER TABLE reconnection_requests ADD CONSTRAINT reconnection_requests_status_check CHECK (status IN ('PENDING', 'APPROVED', 'CONFIRMED'))");
        DB::statement('ALTER TABLE reconnection_requests ADD CONSTRAINT reconnection_requests_fee_check CHECK (fee_amount >= 0)');
        DB::statement("CREATE UNIQUE INDEX reconnection_requests_open_connection_unique ON reconnection_requests (connection_id) WHERE status != 'CONFIRMED'");
        Schema::create('reconnection_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reconnection_request_id')->constrained()->restrictOnDelete();
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->decimal('water_arrears', 20, 2);
            $table->decimal('fee_outstanding', 12, 2);
            $table->boolean('allow_water_arrears');
            $table->boolean('allow_unpaid_fee');
            $table->text('reason')->nullable();
            $table->timestamp('approved_at');
            $table->index(['reconnection_request_id', 'id']);
        });
        DB::statement('ALTER TABLE reconnection_approvals ADD CONSTRAINT reconnection_approvals_amounts_check CHECK (water_arrears >= 0 AND fee_outstanding >= 0)');
        Schema::table('payment_allocations', function (Blueprint $table) {
            $table->unsignedBigInteger('bill_id')->nullable()->change();
            $table->foreignId('reconnection_request_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('account_adjustment_id')->nullable()->constrained()->restrictOnDelete();
            $table->unique(['payment_id', 'reconnection_request_id'], 'payment_allocations_payment_reconnection_unique');
            $table->unique(['payment_id', 'account_adjustment_id'], 'payment_allocations_payment_adjustment_unique');
            $table->index('reconnection_request_id');
            $table->index('account_adjustment_id');
        });
        DB::statement('ALTER TABLE payment_allocations ADD CONSTRAINT payment_allocations_one_target_check CHECK ((CASE WHEN bill_id IS NULL THEN 0 ELSE 1 END + CASE WHEN reconnection_request_id IS NULL THEN 0 ELSE 1 END + CASE WHEN account_adjustment_id IS NULL THEN 0 ELSE 1 END) = 1)');
        Schema::table('payment_allocation_operations', function (Blueprint $table) {
            $table->foreignId('allocated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('allocation_mode')->nullable();
            $table->text('reason')->nullable();
        });
    }

    public function down(): void
    {
        // Never discard fee liabilities or operational/financial audit history.
        // Recover with a reviewed forward migration, or restore a verified pre-migration backup.
        if (DB::table('reconnection_requests')->exists()
            || DB::table('reconnection_approvals')->exists()
            || DB::table('payment_allocations')->whereNull('bill_id')
                ->orWhereNotNull('reconnection_request_id')->orWhereNotNull('account_adjustment_id')->exists()
            || DB::table('payment_allocation_operations')->whereNotNull('allocated_by')
                ->orWhereNotNull('allocation_mode')->orWhereNotNull('reason')->exists()) {
            throw new RuntimeException('Rollback refused: reconnection financial or allocation audit data exists. Use a reviewed forward migration or restore a verified pre-migration backup.');
        }
        Schema::table('payment_allocation_operations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('allocated_by');
            $table->dropColumn(['allocation_mode', 'reason']);
        });
        DB::statement('ALTER TABLE payment_allocations DROP CONSTRAINT payment_allocations_one_target_check');
        Schema::table('payment_allocations', function (Blueprint $table) {
            $table->dropUnique('payment_allocations_payment_reconnection_unique');
            $table->dropUnique('payment_allocations_payment_adjustment_unique');
            $table->dropIndex(['reconnection_request_id']);
            $table->dropIndex(['account_adjustment_id']);
            $table->dropConstrainedForeignId('reconnection_request_id');
            $table->dropConstrainedForeignId('account_adjustment_id');
            $table->unsignedBigInteger('bill_id')->nullable(false)->change();
        });
        Schema::dropIfExists('reconnection_approvals');
        Schema::dropIfExists('reconnection_requests');
    }
};
