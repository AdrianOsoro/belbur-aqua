<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Why a meter could not be read in a month (gate locked, meter buried, dial broken...), reported
        // from the walk list. One report per meter per month; a later visit overwrites it.
        Schema::create('missed_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('connection_id')->constrained()->restrictOnDelete();
            $table->foreignId('meter_installation_id')->constrained()->restrictOnDelete();
            $table->date('billing_period');
            $table->string('reason', 30);
            $table->text('notes')->nullable();
            $table->string('photo_path')->nullable();
            $table->foreignId('reported_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['meter_installation_id', 'billing_period']);
            $table->index(['billing_period', 'connection_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('missed_readings');
    }
};
