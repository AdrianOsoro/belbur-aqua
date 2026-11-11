<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every customer text message, its outcome, and what it was about.
        Schema::create('sms_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 40);
            // What the message is about, e.g. "bill:123". Automatic messages are sent once per subject.
            $table->string('subject', 80)->nullable();
            $table->string('phone', 20)->nullable();
            $table->text('body');
            $table->string('status', 20);
            $table->string('provider_message_id')->nullable();
            $table->text('error')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['customer_id', 'id']);
            $table->index(['status', 'id']);
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE sms_messages ADD CONSTRAINT sms_messages_status_check CHECK (status IN ('QUEUED', 'SENT', 'LOGGED', 'FAILED', 'SKIPPED'))");
            DB::statement('CREATE UNIQUE INDEX sms_messages_once_per_subject ON sms_messages (kind, subject) WHERE subject IS NOT NULL');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_messages');
    }
};
