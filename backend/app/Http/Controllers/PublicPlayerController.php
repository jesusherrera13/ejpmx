<?php

namespace App\Http\Controllers;

use App\Models\Player;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Jugadores en el portal (sin sesión):
 *  - index: todos los jugadores activos, con su equipo y su bateo de carrera
 *  - show: perfil de un jugador, con su carrera por temporada (torneo) y equipo, y sus últimos partidos
 *
 * Equipos y estadísticas salen solo de torneos públicos y activos, como el resto del portal.
 * Los datos personales (CURP, fecha de nacimiento) no se publican.
 */
class PublicPlayerController extends Controller
{
    private const LAST_GAMES = 5;

    private const PITCHING_SUMS = ['outs', 'h', 'r', 'hr', 'bb', 'hbp', 'so'];

    public function __construct(
        private PlayerStatsController $battingCalculator,
        private PublicStatsController $pitchingCalculator,
    ) {
    }

    public function index()
    {
        $players = Player::query()->where('is_active', true)->orderBy('first_name')->orderBy('last_name')->get();
        $teams = $this->currentTeams();

        $batting = $this->publicGames(DB::table('game_batting_lines as l'))
            ->whereNotNull('l.player_id')
            ->groupBy('l.player_id')
            ->selectRaw('l.player_id, SUM(l.ab) as ab, SUM(l.h) as h, SUM(l.hr) as hr, SUM(l.rbi) as rbi')
            ->get()->keyBy('player_id');

        // Juegos como bateador o lanzador (el que hizo ambas cosas cuenta una vez)
        $played = fn (string $table) => $this->publicGames(DB::table("{$table} as l"))
            ->whereNotNull('l.player_id')->select('l.player_id', 'l.game_id');
        $games = DB::query()->fromSub($played('game_batting_lines')->union($played('game_pitching_lines')), 'played')
            ->groupBy('player_id')->selectRaw('player_id, COUNT(*) as g')->pluck('g', 'player_id');

        return response()->json($players->map(function (Player $player) use ($teams, $batting, $games) {
            $line = $batting->get($player->id);

            return $this->identity($player, $teams->get($player->id)) + [
                'g' => (int) ($games[$player->id] ?? 0),
                'avg' => $line && $line->ab > 0 ? round($line->h / $line->ab, 3) : null,
                'hr' => (int) ($line->hr ?? 0),
                'rbi' => (int) ($line->rbi ?? 0),
            ];
        })->values());
    }

    public function show(int $player)
    {
        $player = Player::query()->where('is_active', true)->findOrFail($player);

        $batting = $this->playerLines('game_batting_lines', $player->id);
        $pitching = $this->playerLines('game_pitching_lines', $player->id);
        $winners = $this->wins($pitching);

        $battingStats = fn (Collection $lines) => $this->battingCalculator->batting($lines);
        $pitchingStats = fn (Collection $lines) => $this->pitching($lines, $winners);

        return response()->json($this->identity($player, $this->currentTeams($player->id)->get($player->id)) + [
            'batting' => $this->career($batting, $battingStats),
            'pitching' => $this->career($pitching, $pitchingStats),
            'last_games' => $this->lastGames($batting, $pitching, $battingStats, $pitchingStats),
        ]);
    }

    private function identity(Player $player, ?object $current): array
    {
        return [
            'id' => $player->id,
            'name' => collect([$player->first_name, $player->last_name, $player->second_last_name])->filter()->implode(' '),
            'photo_url' => $player->photo_url,
            'position' => $current?->position,
            'team' => $current ? $this->team($current) : null,
            'tournament' => $current ? ['id' => $current->tournament_id, 'name' => $current->tournament_name] : null,
        ];
    }

    private function team(object $row): array
    {
        return ['id' => $row->team_id, 'name' => $row->team_name, 'short_name' => $row->team_short_name, 'abbreviation' => $row->team_abbreviation];
    }

    /**
     * Equipo y posición de cada jugador en el roster más reciente: [player_id => renglón].
     */
    private function currentTeams(?int $playerId = null): Collection
    {
        return DB::table('tournament_roster_players as r')
            ->join('tournament_team as tt', 'tt.id', '=', 'r.tournament_team_id')
            ->join('teams as t', 't.id', '=', 'tt.team_id')
            ->join('tournaments as tr', 'tr.id', '=', 'r.tournament_id')
            ->leftJoin('fielding_positions as fp', 'fp.id', '=', 'r.fielding_position_id')
            ->where('tr.is_public', true)->where('tr.is_active', true)->whereNull('tr.deleted_at')
            ->when($playerId, fn ($query) => $query->where('r.player_id', $playerId))
            ->orderBy('r.created_at')->orderBy('r.id')
            ->get(['r.player_id', 'fp.code as position', 'tr.id as tournament_id', 'tr.name as tournament_name',
                't.id as team_id', 't.name as team_name', 't.short_name as team_short_name', 't.abbreviation as team_abbreviation'])
            // Con varios, se queda el último
            ->keyBy('player_id');
    }

    // Renglones de box score (alias l) de partidos de torneos públicos
    private function publicGames(Builder $query): Builder
    {
        return $query->join('games as g', 'g.id', '=', 'l.game_id')
            ->join('tournaments as tr', 'tr.id', '=', 'g.tournament_id')
            ->where('tr.is_public', true)->where('tr.is_active', true)->whereNull('tr.deleted_at');
    }

    // Renglones de un jugador, del partido más antiguo al más reciente
    private function playerLines(string $table, int $playerId): Collection
    {
        return $this->publicGames(DB::table("{$table} as l"))
            ->join('teams as t', 't.id', '=', 'l.team_id')
            ->join('teams as home', 'home.id', '=', 'g.home_team_id')
            ->join('teams as away', 'away.id', '=', 'g.away_team_id')
            ->where('l.player_id', $playerId)
            ->orderBy('g.scheduled_at')->orderBy('g.id')
            ->get(['l.*', 'g.scheduled_at', 'g.home_team_id', 'tr.id as tournament_id', 'tr.name as tournament_name',
                't.name as team_name', 't.short_name as team_short_name', 't.abbreviation as team_abbreviation',
                'home.name as home_name', 'away.name as away_name']);
    }

    /**
     * Totales por temporada y equipo, de cada temporada y de la carrera. null si no tiene partidos.
     */
    private function career(Collection $lines, callable $stats): ?array
    {
        if ($lines->isEmpty()) {
            return null;
        }

        return [
            'seasons' => $lines->groupBy('tournament_id')->map(fn (Collection $season) => [
                'tournament' => ['id' => $season->first()->tournament_id, 'name' => $season->first()->tournament_name],
                'teams' => $season->groupBy('team_id')
                    ->map(fn (Collection $rows) => ['team' => $this->team($rows->first()), 'stats' => $stats($rows)])->values(),
                'total' => $stats($season),
            ])->values(),
            'career' => $stats($lines),
        ];
    }

    /**
     * Pitcheo de una lista de partidos. IP va en outs (16 = 5.1).
     */
    private function pitching(Collection $lines, Collection $winners): array
    {
        $stats = [];
        foreach (self::PITCHING_SUMS as $column) {
            $stats[$column] = (int) $lines->sum($column);
        }
        // Sin carreras limpias capturadas, son iguales a las permitidas
        $er = (int) $lines->sum(fn ($line) => $line->er ?? $line->r);
        $outs = $stats['outs'];

        return [
            'g' => $lines->pluck('game_id')->unique()->count(),
            'gs' => $lines->where('pitching_order', 1)->count(),
            'w' => $lines->filter(fn ($line) => $winners->has($line->id))->count(),
        ] + $stats + [
            'er' => $er,
            'era' => $outs ? round($er * 27 / $outs, 2) : null,
            'whip' => $outs ? round(($stats['bb'] + $stats['h']) * 3 / $outs, 2) : null,
        ];
    }

    // Ids de las líneas de pitcheo que se llevaron la victoria, con la misma regla de los líderes
    private function wins(Collection $lines): Collection
    {
        return DB::table('game_pitching_lines as l')
            ->join('games as g', 'g.id', '=', 'l.game_id')
            ->whereIn('l.game_id', $lines->pluck('game_id')->unique()->values())
            ->get(['l.*', 'g.home_team_id', 'g.away_team_id', 'g.home_score', 'g.away_score', 'g.line_score'])
            ->groupBy('game_id')
            ->map(fn (Collection $gameLines) => $this->pitchingCalculator->winningPitcher($gameLines))
            ->filter()
            ->flip();
    }

    private function lastGames(Collection $batting, Collection $pitching, callable $battingStats, callable $pitchingStats): Collection
    {
        return $batting->concat($pitching)->unique('game_id')
            ->sortBy([['scheduled_at', 'desc'], ['game_id', 'desc']])
            ->take(self::LAST_GAMES)
            ->map(function ($line) use ($batting, $pitching, $battingStats, $pitchingStats) {
                $atBat = $batting->where('game_id', $line->game_id);
                $onMound = $pitching->where('game_id', $line->game_id);
                $isHome = $line->team_id === $line->home_team_id;

                return [
                    'game_id' => $line->game_id,
                    'tournament_id' => $line->tournament_id,
                    'date' => substr($line->scheduled_at, 0, 10),
                    'is_home' => $isHome,
                    'opponent' => $isHome ? $line->away_name : $line->home_name,
                    'batting' => $atBat->isEmpty() ? null : $battingStats($atBat),
                    'pitching' => $onMound->isEmpty() ? null : $pitchingStats($onMound),
                ];
            })->values();
    }
}
