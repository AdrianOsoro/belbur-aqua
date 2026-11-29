<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a connection comes on the meter agent's walk in its zone (WalkingRouteService). Empty until the
 * route is set; the walk list puts those meters after the placed ones, by customer name.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connections', function (Blueprint $table) {
            $table->unsignedInteger('route_position')->nullable();
            $table->index(['zone', 'route_position']);
        });
    }

    public function down(): void
    {
        Schema::table('connections', function (Blueprint $table) {
            $table->dropIndex(['zone', 'route_position']);
            $table->dropColumn('route_position');
        });
    }
};
