<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A failed text an administrator has dealt with, taken off the Overview's Today list. The text itself is
        // kept, still failed, on Messages: it is the record of what the customer was (not) told.
        Schema::table('sms_messages', function (Blueprint $table) {
            $table->timestamp('overview_dismissed_at')->nullable();
            $table->foreignId('overview_dismissed_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sms_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('overview_dismissed_by');
            $table->dropColumn('overview_dismissed_at');
        });
    }
};
