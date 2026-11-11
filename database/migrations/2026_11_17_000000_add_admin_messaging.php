<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Customers who asked not to receive announcements. Bills, receipts, reminders and warnings still go.
        Schema::table('customers', function (Blueprint $table) {
            $table->boolean('sms_opt_out')->default(false);
        });

        // One announcement sent by an administrator to a group of customers.
        Schema::create('sms_campaigns', function (Blueprint $table) {
            $table->id();
            $table->text('body');
            $table->string('audience', 40);
            $table->string('audience_label');
            $table->jsonb('audience_options')->nullable();
            $table->unsignedInteger('recipients')->default(0);
            $table->string('status', 20)->default('QUEUED');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_campaigns');
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('sms_opt_out');
        });
    }
};
