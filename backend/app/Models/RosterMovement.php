<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Alta o baja en un torneo: de un equipo (player_id null) o de un jugador en el roster de un equipo.
 * Se registra con la fecha y hora en que ocurrió y quién la hizo.
 */
class RosterMovement extends Model
{
    public const ALTA = 'alta';
    public const BAJA = 'baja';

    public const MOVEMENTS = [self::ALTA, self::BAJA];

    // Origen: a mano desde el panel, por carga de Excel, por alta/baja del equipo completo
    // o por transferencia (baja en un equipo y alta en otro del mismo torneo)
    public const SOURCES = ['manual', 'excel', 'equipo', 'transferencia'];

    protected $fillable = [
        'tournament_id',
        'team_id',
        'player_id',
        'movement',
        'source',
        'season_started',
        'user_id',
        'occurred_at',
    ];

    protected $casts = [
        'season_started' => 'boolean',
        'occurred_at' => 'datetime:Y-m-d H:i:s',
    ];

    /**
     * Registra el movimiento de uno o varios jugadores del mismo equipo, todos con la misma fecha y hora.
     *
     * @param  int[]  $playerIds
     */
    public static function recordPlayers(Tournament $tournament, int $teamId, array $playerIds, string $movement, string $source = 'manual'): ?self
    {
        $last = null;
        $now = now();
        $started = $tournament->hasStarted();

        foreach ($playerIds as $playerId) {
            $last = self::create([
                'tournament_id' => $tournament->id,
                'team_id' => $teamId,
                'player_id' => $playerId,
                'movement' => $movement,
                'source' => $source,
                'season_started' => $started,
                'user_id' => auth()->id(),
                'occurred_at' => $now,
            ]);
        }

        return $last;
    }

    /**
     * Registra el alta o baja de equipos en el torneo. En la baja, también la de cada jugador de su roster
     * (se llama antes de retirar al equipo, mientras el roster existe).
     *
     * @param  int[]  $teamIds
     */
    public static function recordTeams(Tournament $tournament, array $teamIds, string $movement): void
    {
        foreach ($teamIds as $teamId) {
            if ($movement === self::BAJA) {
                $playerIds = TournamentRosterPlayer::where('tournament_id', $tournament->id)
                    ->whereIn('tournament_team_id', fn ($q) => $q->select('id')->from('tournament_team')
                        ->where('tournament_id', $tournament->id)->where('team_id', $teamId))
                    ->pluck('player_id')
                    ->all();
                self::recordPlayers($tournament, $teamId, $playerIds, self::BAJA, 'equipo');
            }

            self::create([
                'tournament_id' => $tournament->id,
                'team_id' => $teamId,
                'player_id' => null,
                'movement' => $movement,
                'source' => 'manual',
                'season_started' => $tournament->hasStarted(),
                'user_id' => auth()->id(),
                'occurred_at' => now(),
            ]);
        }
    }

    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class)->withTrashed();
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
