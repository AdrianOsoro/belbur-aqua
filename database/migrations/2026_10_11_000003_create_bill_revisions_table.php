<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->constrained()->restrictOnDelete();
            $table->foreignId('meter_reading_correction_id')->constrained()->restrictOnDelete();
            $table->jsonb('before');
            $table->jsonb('after');
            $table->timestamps();
            $table->unique(['bill_id', 'meter_reading_correction_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_revisions');
    }
};
