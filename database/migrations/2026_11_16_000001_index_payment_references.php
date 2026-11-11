<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Duplicate-reference checks compare references case- and space-insensitively.
    public function up(): void
    {
        DB::statement('CREATE INDEX payments_reference_key_idx ON payments (UPPER(TRIM(transaction_reference))) WHERE transaction_reference IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS payments_reference_key_idx');
    }
};
