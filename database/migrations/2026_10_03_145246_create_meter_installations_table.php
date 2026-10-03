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
        Schema::create('meter_installations', function (Blueprint $table) {
            $table->id();
        
            $table->foreignId('connection_id')
                ->constrained()
                ->restrictOnDelete();
        
            $table->foreignId('meter_id')
                ->constrained()
                ->restrictOnDelete();
        
            $table->date('installed_at');
            $table->decimal('initial_reading', 12, 4);
        
            $table->date('removed_at')->nullable();
            $table->decimal('final_reading', 12, 4)->nullable();
            $table->text('removal_reason')->nullable();
        
            $table->foreignId('created_by')
                ->constrained('users')
                ->restrictOnDelete();
        
            $table->timestamps();
        });
        DB::statement("
            CREATE UNIQUE INDEX meter_installations_one_active_per_connection
            ON meter_installations (connection_id)
            WHERE removed_at IS NULL
        ");

        DB::statement("
            CREATE UNIQUE INDEX meter_installations_one_active_per_meter
            ON meter_installations (meter_id)
            WHERE removed_at IS NULL
        ");
        
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('meter_installations');
    }
};
