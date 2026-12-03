<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A customer's own statement link (/s/<token>, App\Services\StatementLinks): opens their balance, bills and
        // payments with no login. The link is looked up by the SHA-256 of its token; the token itself is kept only
        // encrypted with the app key, because the bill text is rebuilt when a held text is sent and staff copy the
        // link from the customer's page (a hash alone could do neither).
        Schema::create('statement_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->text('token');
            // The customer's phone (StatementLinks::phoneKey) when the link was made: a link stops working once the
            // customer's number differs, however it changed (an import's mass update fires no model event).
            $table->text('phone');
            // Null when made automatically for a bill text.
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->string('revoked_reason', 20)->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('last_opened_at')->nullable();
            $table->unsignedInteger('opens')->default(0);

            $table->index('customer_id');
        });
        // At most one working link per customer: two at once and "make a new link" would leave the other open.
        DB::statement('CREATE UNIQUE INDEX statement_links_one_active ON statement_links (customer_id) WHERE revoked_at IS NULL');
        DB::statement("ALTER TABLE statement_links ADD CONSTRAINT statement_links_revoked_check CHECK ((revoked_at IS NULL AND revoked_reason IS NULL) OR (revoked_at IS NOT NULL AND revoked_reason IN ('replaced', 'phone_changed', 'turned_off')))");

        // Every opening of a link, so misuse shows (a link forwarded around, opened from many places). The address is
        // kept only as a keyed hash (StatementLinks::ipHash): the same address gives the same hash, nothing more.
        Schema::create('statement_link_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('statement_link_id')->constrained()->cascadeOnDelete();
            $table->timestampTz('viewed_at');
            $table->char('ip_hash', 64);
            $table->string('what', 10);

            $table->index(['statement_link_id', 'viewed_at']);
        });
        DB::statement("ALTER TABLE statement_link_views ADD CONSTRAINT statement_link_views_what_check CHECK (what IN ('page', 'pdf'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('statement_link_views');
        Schema::dropIfExists('statement_links');
    }
};
