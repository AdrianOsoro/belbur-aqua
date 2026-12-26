<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two bulk supply meters, one for each line out of the tanks (client, 26 Dec 2026): Gichobo and Ng'ondu, and Belbur
 * and Kikapu. `zones`: whose bills a meter's water is compared with, so each line's loss can be worked out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('source_meters', fn (Blueprint $table) => $table->jsonb('zones')->nullable());
        DB::statement('ALTER TABLE source_meters DROP CONSTRAINT source_meters_code_check');
        DB::statement("ALTER TABLE source_meters ADD CONSTRAINT source_meters_code_check CHECK (code IN ('EXTRACTION', 'DOMESTIC', 'BULK_SUPPLY', 'BULK_SUPPLY_2'))");

        DB::table('source_meters')->where('code', 'DOMESTIC')->update(['description' => 'Taps off storage used on site, before the bulk supply meters.']);
        DB::table('source_meters')->where('code', 'BULK_SUPPLY')->update([
            'name' => "Bulk supply (Gichobo / Ng'ondu)", 'description' => "Water leaving the tanks towards Gichobo and Ng'ondu.",
            'zones' => json_encode(['Gichobo', "Ng'ondu"]), 'updated_at' => now(),
        ]);
        DB::table('source_meters')->insert([
            'code' => 'BULK_SUPPLY_2', 'name' => 'Bulk supply (Belbur / Kikapu)', 'description' => 'Water leaving the tanks towards Belbur and Kikapu.',
            'zones' => json_encode(['Belbur', 'Kikapu']), 'sort_order' => 4, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Refused by the foreign key once the second meter has readings: they would be lost.
        DB::table('source_meters')->where('code', 'BULK_SUPPLY_2')->delete();
        DB::table('source_meters')->where('code', 'BULK_SUPPLY')->update(['name' => 'Bulk supply', 'description' => 'Water leaving the tanks towards the community network.']);
        DB::table('source_meters')->where('code', 'DOMESTIC')->update(['description' => 'Taps off storage used on site, before the bulk supply meter.']);
        DB::statement('ALTER TABLE source_meters DROP CONSTRAINT source_meters_code_check');
        DB::statement("ALTER TABLE source_meters ADD CONSTRAINT source_meters_code_check CHECK (code IN ('EXTRACTION', 'DOMESTIC', 'BULK_SUPPLY'))");
        Schema::table('source_meters', fn (Blueprint $table) => $table->dropColumn('zones'));
    }
};
