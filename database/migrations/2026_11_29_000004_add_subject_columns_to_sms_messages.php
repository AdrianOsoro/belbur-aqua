<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What each text is about as columns (SmsMessage::subjectParts): texts were joined to their bills by building
 * "bill:<id>" strings in thirteen places. The subject stays: it is what makes a text unique per kind.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sms_messages', function (Blueprint $table) {
            $table->string('subject_type', 30)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->index(['subject_type', 'subject_id']);
        });
        $this->backfill();
    }

    /** The same parsing as SmsMessage::subjectParts, in SQL. */
    public function backfill(): void
    {
        DB::update(<<<'SQL'
            UPDATE sms_messages SET
                subject_type = CASE WHEN subject ~ ? THEN 'bill_correction' ELSE LEFT(split_part(subject, ?, 1), 30) END,
                subject_id = CASE WHEN split_part(subject, ?, 2) ~ '^[0-9]+$' THEN CAST(split_part(subject, ?, 2) AS BIGINT) END
             WHERE subject IS NOT NULL AND subject <> ''
            SQL, ['^bill:[0-9]+:corrected:', ':', ':', ':']);
    }

    public function down(): void
    {
        Schema::table('sms_messages', function (Blueprint $table) {
            $table->dropIndex(['subject_type', 'subject_id']);
            $table->dropColumn(['subject_type', 'subject_id']);
        });
    }
};
