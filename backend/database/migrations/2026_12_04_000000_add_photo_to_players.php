<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Foto del jugador (aditiva): ruta en el disco public (players/xxxx.webp). La sube The Perfect Boxscore desde la
 * ventana Game Stats y la muestra el Game Stats de la captura web.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('players', function (Blueprint $table) {
            if (! Schema::hasColumn('players', 'photo')) {
                $table->string('photo')->nullable()->after('second_last_name');
            }
        });
    }

    public function down(): void
    {
        Schema::table('players', function (Blueprint $table) {
            $table->dropColumn('photo');
        });
    }
};
