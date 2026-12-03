<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Corredor emergente (aditiva): en el turno de un bateador que se embasó, quién entró a correr por él
 * y en qué base.
 *  - runner_order: renglón del lineup (1..n) del corredor emergente; un cambio del mismo turno al bat.
 *  - runner_base: base en que entró (1 a 3). Desde ahí, la carrera, los robos, el revire y el LOB son suyos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('game_plate_appearances', function (Blueprint $table) {
            if (! Schema::hasColumn('game_plate_appearances', 'runner_order')) {
                $table->unsignedSmallInteger('runner_order')->nullable()->after('dp_notation');
            }
            if (! Schema::hasColumn('game_plate_appearances', 'runner_base')) {
                $table->unsignedTinyInteger('runner_base')->nullable()->after('runner_order');
            }
        });
    }

    public function down(): void
    {
        Schema::table('game_plate_appearances', function (Blueprint $table) {
            $table->dropColumn(['runner_order', 'runner_base']);
        });
    }
};
