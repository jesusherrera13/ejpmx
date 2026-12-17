<?php

namespace App\Http\Controllers;

use App\Models\Game;
use App\Models\Player;
use App\Models\Tournament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Posiciones y líderes para el portal (sin sesión): solo torneos públicos y activos.
 *  - featuredStandings: posiciones de algunos torneos al azar (portada)
 *  - standings: posiciones completas de un torneo
 *  - leaders: líderes de bateo (AVG, HR, RBI) y de pitcheo (W, K, ERA) de un torneo (o de uno al azar), como en MLB
 *  - battingStats: bateo de todos los jugadores de un torneo a una fecha (página Estadísticas)
 */
class PublicStatsController extends Controller
{
    // Turnos al bat por partido del equipo para calificar en promedios (MLB usa 3.1 con 9 entradas;
    // los torneos amateur juegan menos entradas)
    private const QUALIFYING_PA_PER_GAME = 2.3;

    // Outs por partido del equipo para calificar en ERA (MLB: 1 entrada por partido)
    private const QUALIFYING_OUTS_PER_GAME = 3;

    private const LEADERS_PER_CATEGORY = 5;

    public function __construct(
        private StandingsController $standingsCalculator,
        private PlayerStatsController $statsCalculator,
    ) {
    }

    public function featuredStandings(Request $request)
    {
        $count = $request->validate(['count' => 'nullable|integer|min:1|max:6'])['count'] ?? 3;

        // Al azar, pero primero los que ya tienen partidos con marcador
        $tournaments = $this->publicTournaments()
            ->withCount(['games as played_count' => fn ($q) => $q->whereNotNull('home_score')->whereNotNull('away_score')])
            ->get()
            ->shuffle()
            ->sortByDesc(fn ($t) => $t->played_count > 0)
            ->take($count);

        return response()->json($tournaments->map(fn (Tournament $tournament) => $this->standingsPayload($request, $tournament))->values());
    }

    public function standings(Request $request, Tournament $tournament)
    {
        $this->ensurePublic($tournament);

        return response()->json($this->standingsPayload($request, $tournament));
    }

    public function leaders(Request $request)
    {
        $validated = $request->validate(['tournament_id' => 'nullable|integer']);

        if (isset($validated['tournament_id'])) {
            $tournament = $this->publicTournaments()->findOrFail($validated['tournament_id']);
        } else {
            // Al azar entre los que ya tienen bateo capturado; si ninguno, cualquiera público
            $tournament = $this->publicTournaments()->whereHas('games.battingLines')->inRandomOrder()->first()
                ?? $this->publicTournaments()->inRandomOrder()->first();
        }

        if (! $tournament) {
            return response()->json(['tournament' => null, 'categories' => []]);
        }

        $stats = $this->statsCalculator->stats(new Request(), $tournament);
        $teamGames = $this->teamGames($tournament, $stats['date']);
        $players = collect($stats['players']);
        $qualified = $players->filter(fn ($p) => $this->qualifies($p, $teamGames));

        $pitchers = $this->pitchingStats($tournament, $stats['date']);
        $qualifiedPitchers = $pitchers->filter(fn ($p) => $p['outs'] > 0 && $p['outs'] >= ($teamGames[$p['team']['id']] ?? 0) * self::QUALIFYING_OUTS_PER_GAME);

        $rate = fn ($value) => $value === null ? null : ltrim(number_format($value, 3), '0');

        $categories = [
            $this->playerCategory('batting', 'avg', 'Porcentaje de bateo', 'AVG', $qualified, $rate),
            $this->playerCategory('batting', 'hr', 'Home runs', 'HR', $players),
            $this->playerCategory('batting', 'rbi', 'Carreras impulsadas', 'RBI', $players),
            $this->playerCategory('pitching', 'w', 'Juegos ganados', 'W', $pitchers),
            $this->playerCategory('pitching', 'so', 'Ponches', 'K', $pitchers),
            // ERA: gana el más bajo, y 0.00 también cuenta
            $this->playerCategory('pitching', 'era', 'Efectividad', 'ERA', $qualifiedPitchers, fn ($v) => number_format($v, 2), ascending: true),
        ];

        // Foto de cada líder (una sola consulta)
        $ids = collect($categories)->flatMap(fn ($c) => $c['leaders']->pluck('player_id'))->unique()->values();
        $photos = Player::withTrashed()->whereIn('id', $ids)->get()->mapWithKeys(fn (Player $p) => [$p->id => $p->photo_url]);
        foreach ($categories as &$category) {
            $category['leaders'] = $category['leaders']->map(fn ($entry) => $entry + ['photo_url' => $photos[$entry['player_id']] ?? null])->values();
        }
        unset($category);

        return response()->json([
            'tournament' => ['id' => $tournament->id, 'name' => $tournament->name],
            'date' => $stats['date'],
            'games' => $stats['games'],
            'categories' => $categories,
        ]);
    }

    /**
     * Bateo de todos los jugadores del torneo a la fecha (sin fecha, hoy), como Estadísticas del panel.
     * Cada jugador trae su foto y si califica para los promedios (mismos turnos mínimos que los líderes).
     */
    public function battingStats(Request $request, Tournament $tournament)
    {
        $this->ensurePublic($tournament);

        $stats = $this->statsCalculator->stats($request, $tournament);
        $teamGames = $this->teamGames($tournament, $stats['date']);
        $players = collect($stats['players']);

        $photos = Player::withTrashed()->whereIn('id', $players->pluck('player_id')->unique())->get()
            ->mapWithKeys(fn (Player $p) => [$p->id => $p->photo_url]);

        return response()->json([
            'tournament' => ['id' => $tournament->id, 'name' => $tournament->name],
            'date' => $stats['date'],
            'games' => $stats['games'],
            'players' => $players->map(fn ($p) => $p + [
                'qualified' => $this->qualifies($p, $teamGames),
                'photo_url' => $photos[$p['player_id']] ?? null,
            ])->values(),
        ]);
    }

    /**
     * Partidos terminados de cada equipo hasta la fecha: [team_id => juegos]. Un partido en juego no cuenta
     * (sus turnos sí suman al jugador), para no exigir de golpe los turnos de un juego que aún no acaba.
     */
    private function teamGames(Tournament $tournament, string $date): Collection
    {
        $counts = [];
        $games = Game::where('tournament_id', $tournament->id)
            ->whereNotNull('home_score')
            ->whereNotNull('away_score')
            ->whereDate('scheduled_at', '<=', $date)
            ->get(['id', 'scheduled_at', 'status', 'home_team_id', 'away_team_id', 'home_score', 'away_score']);

        foreach ($games as $game) {
            if ($game->effectiveStatus() !== 'final') {
                continue;
            }
            foreach ([$game->home_team_id, $game->away_team_id] as $teamId) {
                $counts[$teamId] = ($counts[$teamId] ?? 0) + 1;
            }
        }

        return collect($counts);
    }

    /**
     * Califica para los promedios: suficientes apariciones al bat por partido de su equipo.
     */
    private function qualifies(array $player, Collection $teamGames): bool
    {
        return $player['pa'] > 0 && $player['pa'] >= ($teamGames[$player['team']['id']] ?? 0) * self::QUALIFYING_PA_PER_GAME;
    }

    /**
     * Pitcheo por jugador y equipo a la fecha: G, outs, IP, K, ER, ERA y W (ver winningPitcher).
     */
    private function pitchingStats(Tournament $tournament, string $date): Collection
    {
        $lines = DB::table('game_pitching_lines')
            ->join('games', 'games.id', '=', 'game_pitching_lines.game_id')
            ->leftJoin('players', 'players.id', '=', 'game_pitching_lines.player_id')
            ->join('teams', 'teams.id', '=', 'game_pitching_lines.team_id')
            ->where('games.tournament_id', $tournament->id)
            ->whereDate('games.scheduled_at', '<=', $date)
            ->get([
                'game_pitching_lines.*',
                'games.home_team_id', 'games.away_team_id', 'games.home_score', 'games.away_score', 'games.line_score',
                'players.first_name', 'players.last_name', 'players.second_last_name',
                'teams.name as team_name', 'teams.short_name as team_short_name', 'teams.abbreviation as team_abbreviation',
            ]);

        // Juegos ganados: id de la línea de pitcheo que se lleva la victoria en cada juego terminado
        $winners = $lines->groupBy('game_id')
            ->map(fn (Collection $gameLines) => $this->winningPitcher($gameLines))
            ->filter()
            ->flip();

        return $lines->whereNotNull('player_id')
            ->groupBy(fn ($line) => "{$line->player_id}-{$line->team_id}")
            ->map(function (Collection $playerLines) use ($winners) {
                $first = $playerLines->first();
                $outs = (int) $playerLines->sum('outs');
                $er = (int) $playerLines->sum(fn ($line) => $line->er ?? $line->r);

                return [
                    'player_id' => $first->player_id,
                    'name' => collect([$first->first_name, $first->last_name, $first->second_last_name])->filter()->implode(' '),
                    'position' => 'P',
                    'team' => ['id' => $first->team_id, 'name' => $first->team_name, 'short_name' => $first->team_short_name, 'abbreviation' => $first->team_abbreviation],
                    'g' => $playerLines->pluck('game_id')->unique()->count(),
                    'outs' => $outs,
                    'so' => (int) $playerLines->sum('so'),
                    'er' => $er,
                    // 9 entradas = 27 outs
                    'era' => $outs ? round($er * 27 / $outs, 2) : null,
                    'w' => $playerLines->filter(fn ($line) => $winners->has($line->id))->count(),
                ];
            })->values();
    }

    /**
     * Pitcher ganador (regla 9.17, a nivel de entrada porque el line score no dice en qué turno cayó cada carrera):
     * el del equipo ganador que estaba en el juego cuando su equipo tomó la ventaja definitiva. Si es el abridor y
     * no completó 5 entradas (4 en juegos de 5 o menos), se la lleva el relevista que sacó más outs.
     * Devuelve el id de la línea de pitcheo, o null si el juego no tiene un ganador al que asignarla.
     */
    private function winningPitcher(Collection $gameLines): ?int
    {
        $game = $gameLines->first();
        if ($game->home_score === null || $game->away_score === null || $game->home_score == $game->away_score) {
            return null;
        }

        $homeWins = $game->home_score > $game->away_score;
        $winnerId = $homeWins ? $game->home_team_id : $game->away_team_id;
        $pitchers = $gameLines->where('team_id', $winnerId)->sortBy('pitching_order')->values();
        if ($pitchers->isEmpty()) {
            return null;
        }

        $lineScore = json_decode($game->line_score ?? '[]', true) ?: [];
        $away = array_map('intval', $lineScore['away'] ?? []);
        $home = array_map('intval', $lineScore['home'] ?? []);
        $innings = max(count($away), count($home));

        // Entrada en que el ganador tomó la ventaja para siempre (la última vez que pasó de no ir arriba a ir arriba)
        $leadInning = null;
        $awayRuns = $homeRuns = 0;
        $winnerAhead = false;
        for ($i = 0; $i < $innings; $i++) {
            $awayRuns += $away[$i] ?? 0;
            $this->trackLead($homeWins, $awayRuns, $homeRuns, $winnerAhead, $leadInning, $i + 1);
            $homeRuns += $home[$i] ?? 0;
            $this->trackLead($homeWins, $awayRuns, $homeRuns, $winnerAhead, $leadInning, $i + 1);
        }

        // Pitcher del ganador en el juego en ese momento: el local tomó la ventaja bateando en la baja (su pitcher
        // es el que lanzó la alta de esa entrada); el visitante en la alta (el de la baja anterior)
        $pitchedThrough = $leadInning === null ? null : ($homeWins ? $leadInning : $leadInning - 1);
        $record = $pitchedThrough === null
            ? $pitchers->first()
            : $pitchers->filter(fn ($p) => ($p->entered_inning ?? 1) <= max($pitchedThrough, 1))->last() ?? $pitchers->first();

        $starter = $pitchers->first();
        // Entradas jugadas (el line score trae null en las que no se jugaron)
        $played = max(count(array_filter($lineScore['away'] ?? [], fn ($v) => $v !== null)), count(array_filter($lineScore['home'] ?? [], fn ($v) => $v !== null)));
        $starterOuts = $played > 0 && $played <= 5 ? 12 : 15;
        if ($record->id === $starter->id && $pitchers->count() > 1 && $starter->outs < $starterOuts) {
            $record = $pitchers->slice(1)->sortByDesc('outs')->first();
        }

        return $record->player_id ? $record->id : null;
    }

    private function trackLead(bool $homeWins, int $awayRuns, int $homeRuns, bool &$winnerAhead, ?int &$leadInning, int $inning): void
    {
        $ahead = $homeWins ? $homeRuns > $awayRuns : $awayRuns > $homeRuns;
        if ($ahead && ! $winnerAhead) {
            $leadInning = $inning;
        }
        $winnerAhead = $ahead;
    }

    private function playerCategory(string $group, string $key, string $label, string $abbr, Collection $players, ?callable $format = null, bool $ascending = false): array
    {
        return [
            'group' => $group,
            'key' => $key,
            'label' => $label,
            'abbr' => $abbr,
            'type' => 'player',
            'leaders' => $players
                ->filter(fn ($p) => $p[$key] !== null && ($ascending || $p[$key] > 0))
                ->sort(fn ($a, $b) => $ascending
                    ? [$a[$key], $a['name']] <=> [$b[$key], $b['name']]
                    : [$b[$key], $a['name']] <=> [$a[$key], $b['name']])
                ->take(self::LEADERS_PER_CATEGORY)
                ->map(fn ($p) => [
                    'player_id' => $p['player_id'],
                    'name' => $p['name'],
                    'position' => $p['position'],
                    'team' => $p['team'],
                    'value' => $p[$key],
                    'display' => $format ? $format($p[$key]) : (string) $p[$key],
                ])->values(),
        ];
    }

    private function standingsPayload(Request $request, Tournament $tournament): array
    {
        $data = $this->standingsCalculator->standings($request, $tournament);

        return [
            'tournament' => ['id' => $tournament->id, 'name' => $tournament->name],
            'date' => $data['date'],
            'games_played' => $data['games_played'],
            'games_total' => $data['games_total'],
            'standings' => collect($data['standings'])->map(fn ($row) => [
                'team' => [
                    'id' => $row['team']->id,
                    'name' => $row['team']->name,
                    'short_name' => $row['team']->short_name,
                    'abbreviation' => $row['team']->abbreviation,
                ],
            ] + collect($row)->except('team')->all())->values(),
        ];
    }

    private function publicTournaments(): Builder
    {
        return Tournament::query()->where('is_public', true)->where('is_active', true);
    }

    private function ensurePublic(Tournament $tournament): void
    {
        abort_unless($tournament->is_public && $tournament->is_active, 404);
    }
}
