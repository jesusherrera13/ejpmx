<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bitácora de altas y bajas de un torneo: de equipos (player_id null) y de jugadores en el roster de un equipo.
 * Una baja con season_started = true es la de un jugador que ya jugó la temporada (el torneo ya tenía partidos).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roster_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tournament_id')->constrained()->cascadeOnDelete();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('player_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('movement', 10); // alta | baja
            $table->string('source', 20)->default('manual'); // manual | excel | equipo
            $table->boolean('season_started')->default(false);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('occurred_at');
            $table->timestamps();

            $table->index(['tournament_id', 'team_id']);
            $table->index(['tournament_id', 'player_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('roster_movements');
    }
};
