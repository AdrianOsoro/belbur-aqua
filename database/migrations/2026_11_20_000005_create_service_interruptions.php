<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Planned maintenance and unplanned outages: which zones lose water and when. Customers in those
        // zones are texted at the start and when supply is restored.
        Schema::create('service_interruptions', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 10); // PLANNED | UNPLANNED
            $table->string('cause', 200);
            // Zone names affected; an empty list means the whole network.
            $table->jsonb('zones');
            $table->timestampTz('starts_at');
            $table->timestampTz('expected_end_at')->nullable();
            $table->timestampTz('ended_at')->nullable();
            $table->boolean('notify')->default(true);
            $table->timestamp('notice_sent_at')->nullable();
            $table->timestamp('restored_sent_at')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('ended_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['ended_at', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_interruptions');
    }
};
