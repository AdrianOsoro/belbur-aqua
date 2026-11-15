<?php

use App\Sms\SkipReason;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Why a text was skipped, as a value (App\Sms\SkipReason): the retry rules read it instead of matching the start
 * of the error wording, which three places did with lists that had drifted apart.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sms_messages', function (Blueprint $table) {
            $table->string('skip_reason', 40)->nullable();
        });
        DB::table('sms_messages')->where('status', 'SKIPPED')->select('id', 'error')->orderBy('id')
            ->chunkById(1000, function ($rows): void {
                foreach ($rows->groupBy(fn ($row) => SkipReason::fromError($row->error)->value) as $reason => $group) {
                    DB::table('sms_messages')->whereIn('id', $group->pluck('id'))->update(['skip_reason' => $reason]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('sms_messages', function (Blueprint $table) {
            $table->dropColumn('skip_reason');
        });
    }
};
