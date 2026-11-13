<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // One open request per connection: a cancelled request is closed too. Counting it as open stopped the
        // connection from ever getting a new request (and so from being reconnected).
        DB::statement('DROP INDEX IF EXISTS reconnection_requests_open_connection_unique');
        DB::statement("CREATE UNIQUE INDEX reconnection_requests_open_connection_unique ON reconnection_requests (connection_id) WHERE status IN ('PENDING', 'APPROVED')");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS reconnection_requests_open_connection_unique');
        DB::statement("CREATE UNIQUE INDEX reconnection_requests_open_connection_unique ON reconnection_requests (connection_id) WHERE status != 'CONFIRMED'");
    }
};
