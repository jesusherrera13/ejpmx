<?php

namespace App\Http\Controllers;

use App\Models\Player;
use App\Models\RosterMovement;
use Illuminate\Support\Facades\DB;

/**
 * Historial de un jugador: un renglón por cada torneo y equipo en el que ha participado, del más reciente
 * al más antiguo. Se arma con el roster actual, la bitácora de altas y bajas y los box scores, porque quien
 * salió de un equipo ya no está en el roster y las bajas anteriores a la bitácora no quedaron registradas.
 */
class PlayerHistoryController extends Controller
{
    public function index(Player $player)
    {
        $this->ensureOwner($player);

        $rosters = DB::table('tournament_roster_players as rp')
            ->join('tournament_team as tt', 'tt.id', '=', 'rp.tournament_team_id')
            ->leftJoin('fielding_positions as fp', 'fp.id', '=', 'rp.fielding_position_id')
            ->where('rp.player_id', $player->id)
            ->get(['rp.tournament_id', 'tt.team_id', 'rp.created_at', 'fp.name as position'])
            ->keyBy(fn ($row) => $this->key($row));

        $movements = DB::table('roster_movements')
            ->where('player_id', $player->id)
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get(['tournament_id', 'team_id', 'movement', 'season_started', 'occurred_at'])
            ->groupBy(fn ($row) => $this->key($row));

        // Partidos con box score, como bateador o lanzador (el que hizo ambas cosas cuenta una vez)
        $lines = fn (string $table) => DB::table($table)->where('player_id', $player->id)->select('game_id', 'team_id');
        $games = DB::query()
            ->fromSub($lines('game_batting_lines')->union($lines('game_pitching_lines')), 'played')
            ->join('games', 'games.id', '=', 'played.game_id')
            ->groupBy('games.tournament_id', 'played.team_id')
            ->get(['games.tournament_id', 'played.team_id', DB::raw('count(*) as games'), DB::raw('max(games.scheduled_at) as last_game')])
            ->keyBy(fn ($row) => $this->key($row));

        // Quien salió antes de iniciar la temporada y no jugó no participó con ese equipo
        $participated = $movements->filter(fn ($rows) => $rows->contains(fn ($row) => (bool) $row->season_started));
        $keys = $rosters->keys()->merge($participated->keys())->merge($games->keys())->unique();
        $pairs = $keys->map(fn ($key) => array_map('intval', explode('-', $key)));

        $tournaments = DB::table('tournaments')->whereNull('deleted_at')->whereIn('id', $pairs->pluck(0))->pluck('name', 'id');
        $teams = DB::table('teams')->whereIn('id', $pairs->pluck(1))->pluck('name', 'id');

        $history = $keys
            ->map(function ($key) use ($rosters, $movements, $games, $tournaments, $teams) {
                [$tournamentId, $teamId] = array_map('intval', explode('-', $key));
                $roster = $rosters->get($key);
                $log = $movements->get($key, collect());

                // Fechas de su última estancia en el equipo; null si es anterior a la bitácora
                $joined = $roster ? $roster->created_at : $log->where('movement', RosterMovement::ALTA)->last()?->occurred_at;
                $left = $roster ? null : $log->where('movement', RosterMovement::BAJA)->last()?->occurred_at;

                return [
                    'id' => $key,
                    'tournament_id' => $tournamentId,
                    'tournament' => $tournaments->get($tournamentId),
                    'team_id' => $teamId,
                    'team' => $teams->get($teamId),
                    'position' => $roster?->position,
                    'games' => (int) ($games->get($key)?->games ?? 0),
                    'joined_at' => $joined,
                    'left_at' => $left,
                    'is_current' => $roster !== null,
                    'last_activity' => max($joined, $left, $games->get($key)?->last_game),
                ];
            })
            ->filter(fn ($row) => $row['tournament'] !== null)
            ->sortBy([['last_activity', 'desc'], ['tournament_id', 'desc']])
            ->map(fn ($row) => collect($row)->except('last_activity'))
            ->values();

        return response()->json($history);
    }

    private function key(object $row): string
    {
        return "{$row->tournament_id}-{$row->team_id}";
    }
}
