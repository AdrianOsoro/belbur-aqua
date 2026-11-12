<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An agreed plan for clearing arrears in instalments, on top of new bills. While it is ACTIVE the
        // customer gets no overdue reminders and is not listed for disconnection; a missed instalment
        // makes it BROKEN and they return to normal collections.
        Schema::create('payment_arrangements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->decimal('total_amount', 12, 2);
            $table->string('status', 12)->default('ACTIVE');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('end_reason')->nullable();
            $table->timestamps();
            $table->index(['customer_id', 'status']);
        });
        DB::statement("ALTER TABLE payment_arrangements ADD CONSTRAINT payment_arrangements_status_check CHECK (status IN ('ACTIVE', 'COMPLETED', 'BROKEN', 'CANCELLED'))");
        DB::statement('ALTER TABLE payment_arrangements ADD CONSTRAINT payment_arrangements_amount_check CHECK (total_amount > 0)');
        // One active plan per customer.
        DB::statement("CREATE UNIQUE INDEX payment_arrangements_one_active ON payment_arrangements (customer_id) WHERE status = 'ACTIVE'");

        Schema::create('payment_arrangement_instalments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_arrangement_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->date('due_date');
            $table->decimal('amount', 12, 2);
            $table->timestamp('reminded_at')->nullable();
            $table->timestamps();
            $table->unique(['payment_arrangement_id', 'sequence']);
        });

        // A pause on reminders and disconnection for a customer, until a date, with a reason (a billing
        // dispute under investigation, a hospital stay, a funeral).
        Schema::create('collection_holds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->date('until');
            $table->text('reason');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->foreignId('released_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['customer_id', 'until']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collection_holds');
        Schema::dropIfExists('payment_arrangement_instalments');
        Schema::dropIfExists('payment_arrangements');
    }
};
