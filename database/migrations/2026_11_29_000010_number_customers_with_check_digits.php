<?php

use App\Support\CustomerNumber;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer numbers become five digits with a check digit (10427) instead of CUS- and eight random letters
 * and digits, which customers mistyped on M-Pesa (O for 0, I for 1). Existing customers are renumbered in
 * the order they were added; each keeps the old number in previous_customer_number, so a payment or a
 * search with it still finds them.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE SEQUENCE IF NOT EXISTS '.CustomerNumber::SEQUENCE.' START WITH 1000 MINVALUE 1000');

        Schema::table('customers', function (Blueprint $table) {
            $table->string('previous_customer_number', 30)->nullable()->unique();
        });

        DB::table('customers')->orderBy('id')->select('id', 'customer_number')->lazyById()
            ->reject(fn (object $customer): bool => CustomerNumber::isValid($customer->customer_number))
            ->each(fn (object $customer) => DB::table('customers')->where('id', $customer->id)->update([
                'customer_number' => CustomerNumber::next(),
                'previous_customer_number' => $customer->customer_number,
            ]));
    }

    public function down(): void
    {
        DB::table('customers')->whereNotNull('previous_customer_number')
            ->update(['customer_number' => DB::raw('previous_customer_number')]);

        Schema::table('customers', function (Blueprint $table) {
            $table->dropUnique(['previous_customer_number']);
            $table->dropColumn('previous_customer_number');
        });

        DB::statement('DROP SEQUENCE IF EXISTS '.CustomerNumber::SEQUENCE);
    }
};
