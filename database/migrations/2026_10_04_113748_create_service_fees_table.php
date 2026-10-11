<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_fees', function (Blueprint $table) {
            $table->id();

            $table->foreignId('connection_id')
                ->constrained()
                ->restrictOnDelete();

            $table->decimal('standard_fee', 12, 2);

            $table->decimal('piping_fee', 12, 2)
                ->default(0);

            $table->date('assessed_at');

            $table->text('notes')
                ->nullable();

            $table->foreignId('created_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestampsTz();

            /*
             * One New Service Fee per physical connection.
             */
            $table->unique('connection_id');
        });

        DB::statement('
            ALTER TABLE service_fees
            ADD CONSTRAINT service_fees_standard_fee_check
            CHECK (standard_fee >= 0)
        ');

        DB::statement('
            ALTER TABLE service_fees
            ADD CONSTRAINT service_fees_piping_fee_check
            CHECK (piping_fee >= 0)
        ');

        DB::statement('
            ALTER TABLE service_fees
            ADD CONSTRAINT service_fees_total_fee_check
            CHECK ((standard_fee + piping_fee) > 0)
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('service_fees');
    }
};
