<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The zones a connection can be in. connections.zone keeps the zone's name (so reports, the walk
        // list and messages read it as before) but must now name a zone; renaming a zone renames it on
        // every connection through ON UPDATE CASCADE.
        Schema::create('zones', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            // Walk-list order: lower first.
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        DB::statement("UPDATE connections SET zone = NULLIF(REGEXP_REPLACE(TRIM(zone), '\\s+', ' ', 'g'), '') WHERE zone IS NOT NULL");
        DB::statement('INSERT INTO zones (name, sort_order, created_at, updated_at)
            SELECT name, (ROW_NUMBER() OVER (ORDER BY name)) * 10, NOW(), NOW()
              FROM (SELECT DISTINCT zone AS name FROM connections WHERE zone IS NOT NULL) z');
        DB::statement('ALTER TABLE connections ADD CONSTRAINT connections_zone_foreign FOREIGN KEY (zone) REFERENCES zones (name) ON UPDATE CASCADE ON DELETE RESTRICT');

        // Settings an administrator can change on screen. Each overrides the config value of the same
        // key (config/billing.php, config/sms.php); a missing row means the config value applies.
        Schema::create('settings', function (Blueprint $table) {
            $table->string('key', 100)->primary();
            $table->jsonb('value');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
        DB::statement('ALTER TABLE connections DROP CONSTRAINT IF EXISTS connections_zone_foreign');
        Schema::dropIfExists('zones');
    }
};
