<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pitcheo por jugador de un partido (pestaña Lanzadores del scorecard): un renglón por lanzador de cada equipo,
 * el abridor primero y los relevistas con la entrada y los outs que había cuando entraron.
 * outs = outs que sacó (IN = outs / 3: 16 outs = 5.1). er null = igual a las carreras (R).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_pitching_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained()->cascadeOnDelete();
            $table->foreignId('team_id')->constrained()->restrictOnDelete();
            $table->foreignId('player_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('placeholder', 40)->nullable();
            $table->unsignedSmallInteger('pitching_order');
            $table->unsignedTinyInteger('entered_inning')->nullable();
            $table->unsignedTinyInteger('entered_outs')->nullable();
            $table->unsignedSmallInteger('outs')->default(0);
            $table->unsignedSmallInteger('h')->default(0);
            $table->unsignedSmallInteger('singles')->default(0);
            $table->unsignedSmallInteger('doubles')->default(0);
            $table->unsignedSmallInteger('triples')->default(0);
            $table->unsignedSmallInteger('hr')->default(0);
            $table->unsignedSmallInteger('r')->default(0);
            $table->unsignedSmallInteger('er')->nullable();
            $table->unsignedSmallInteger('so')->default(0);
            $table->unsignedSmallInteger('bb')->default(0);
            $table->unsignedSmallInteger('hbp')->default(0);
            $table->unsignedSmallInteger('pitches')->default(0);
            $table->unsignedSmallInteger('balks')->default(0);
            $table->timestamps();

            $table->index(['game_id', 'team_id', 'pitching_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_pitching_lines');
    }
};
