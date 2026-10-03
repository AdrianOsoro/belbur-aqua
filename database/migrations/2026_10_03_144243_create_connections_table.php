<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('connections', function (Blueprint $table) {
            $table->id();
        
            $table->string('connection_number', 30)->unique();
        
            $table->foreignId('customer_id')
                ->constrained()
                ->restrictOnDelete();
        
            $table->string('zone', 100)->nullable();
            $table->text('address')->nullable();
            $table->date('connected_at')->nullable();
            $table->string('status', 20)->default('ACTIVE');
        
            $table->timestamps();
        });

        DB::statement("
        ALTER TABLE connections
        ADD CONSTRAINT connections_status_check
        CHECK (status IN ('PENDING', 'ACTIVE', 'DISCONNECTED', 'CLOSED'))
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('connections');
    }
};
