<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pitcheo de un jugador en un partido (pestaña Lanzadores del scorecard).
 * outs: outs que sacó (IN = outs / 3, p. ej. 16 = 5.1); H hits (1B, 2B, 3B, HR), R carreras,
 * ER carreras limpias (null = igual a R), SO ponches, BB bases por bolas, HBP golpeados,
 * pitches número de lanzamientos, balks.
 * El abridor es el primero (pitching_order 1); los relevistas entran en entered_inning con entered_outs outs.
 */
class GamePitchingLine extends Model
{
    // Columnas que se calculan del scorecard (los turnos del equipo contrario)
    public const STATS = ['outs', 'h', 'singles', 'doubles', 'triples', 'hr', 'r', 'so', 'bb', 'hbp'];

    // Columnas que se capturan a mano
    public const MANUAL = ['pitches', 'balks'];

    protected $fillable = [
        'game_id',
        'team_id',
        'player_id',
        'placeholder',
        'pitching_order',
        'entered_inning',
        'entered_outs',
        'er',
        ...self::STATS,
        ...self::MANUAL,
    ];

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class)->withTrashed();
    }
}
