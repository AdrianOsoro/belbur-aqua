<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A customer's text also sent to their second phone: its own row (status, delivery report, the daily
        // limit), pointing at the text it copies. One copy per text.
        Schema::table('sms_messages', function (Blueprint $table) {
            $table->foreignId('copy_of_id')->nullable()->unique()->constrained('sms_messages')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sms_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('copy_of_id');
        });
    }
};
