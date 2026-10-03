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
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
        
            $table->string('customer_number', 30)->unique();
            $table->string('name', 150);
            $table->string('phone', 30)->nullable();
            $table->string('status', 20)->default('ACTIVE');
            $table->string('legacy_customer_id', 50)->nullable()->unique();
        
            $table->timestamps();
        });

        DB::statement("
        ALTER TABLE customers
        ADD CONSTRAINT customers_status_check
        CHECK (status IN ('ACTIVE', 'INACTIVE'))
        ");

    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
