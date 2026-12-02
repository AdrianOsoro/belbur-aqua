<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who to call first among the customers due for disconnection, with the reasons (collection-priority from
        // belbur-aqua-rust, collections:prioritise each morning). Replaced as a whole on each run.
        Schema::create('collection_priorities', function (Blueprint $table) {
            $table->foreignId('customer_id')->primary()->constrained()->cascadeOnDelete();
            $table->integer('score');
            $table->jsonb('reasons');
            $table->timestampTz('computed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collection_priorities');
    }
};
