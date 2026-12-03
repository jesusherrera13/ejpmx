<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Foto para la tarjeta de temporada del jugador (aditiva), aparte de la foto de perfil: ruta en el disco
 * public (players/{id}-card.webp). La suben el Game Stats de la web y The Perfect Boxscore en la vista Temporada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('players', function (Blueprint $table) {
            if (! Schema::hasColumn('players', 'card_photo')) {
                $table->string('card_photo')->nullable()->after('photo');
            }
        });
    }

    public function down(): void
    {
        Schema::table('players', function (Blueprint $table) {
            $table->dropColumn('card_photo');
        });
    }
};
