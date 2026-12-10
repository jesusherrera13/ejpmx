<?php

namespace App\Http\Controllers;

use App\Models\Game;
use App\Models\GameBattingLine;
use App\Models\GamePitchingLine;
use App\Models\GamePlateAppearance;
use App\Models\Player;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\User;
use App\Services\PlayerPhoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * API de la app de escritorio The Perfect Boxscore (/api/boxscore/*).
 *
 * Login con usuario (correo o nombre) y contraseña → token de Sanctum con la habilidad
 * "boxscore". Con él la app lee torneos, partidos, rosters y el box score de cada partido,
 * y guarda el scorecard que se captura en ella (lineup y jugadas) y las fotos de cada jugador (perfil y
 * tarjeta); también da las estadísticas de bateo de la temporada.
 * Mismas reglas de visibilidad que la web: los administradores ven todo; el resto, lo suyo.
 *
 * Contrato propio para que los cambios de la web no rompan la app.
 */
class BoxscoreAppController extends Controller
{
    // ------------------------------------------------------------- sesión
    public function login(Request $request): JsonResponse
    {
        $fields = $request->validate([
            'usuario' => 'required|string|max:255',
            'password' => 'required|string|max:255',
        ]);

        $user = $this->findUser(trim($fields['usuario']));

        if (! $user || ! Hash::check($fields['password'], $user->password)) {
            return response()->json(['message' => 'Usuario o contraseña incorrectos.'], 401);
        }

        $token = $user->createToken(
            config('boxscore.token_name'),
            [config('boxscore.token_ability')],
            now()->addMinutes(config('boxscore.token_minutes'))
        );

        return response()->json([
            'success' => true,
            'token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
            'user' => $this->userData($user),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->userData($request->user())]);
    }

    public function logout(Request $request): JsonResponse
    {
        // Sólo el token de la app; las sesiones de la web siguen abiertas
        $request->user()->currentAccessToken()->delete();

        return response()->json(['success' => true]);
    }

    // ------------------------------------------------------------- consultas
    public function tournaments(Request $request): JsonResponse
    {
        $data = Tournament::visibleTo($request->user())
            ->where('is_active', true)
            ->orderByRaw('LOWER(name)')
            ->get(['id', 'name', 'games_per_series'])
            ->map(fn (Tournament $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'games_per_series' => $t->games_per_series,
            ]);

        return response()->json(['data' => $data]);
    }

    public function games(Tournament $tournament): JsonResponse
    {
        $this->ensureOwner($tournament);

        $data = $tournament->games()
            ->with(['homeTeam:id,name,short_name,abbreviation', 'awayTeam:id,name,short_name,abbreviation'])
            ->orderBy('matchday')
            ->orderBy('scheduled_at')
            ->orderBy('game_number')
            ->get()
            ->map(fn (Game $g) => $this->gameData($g));

        return response()->json(['data' => $data]);
    }

    public function rosters(Tournament $tournament): JsonResponse
    {
        $this->ensureOwner($tournament);

        $teams = $tournament->teams()
            ->get(['teams.id', 'teams.name', 'teams.short_name', 'teams.abbreviation']);
        $rosters = $this->rosterPlayers($tournament, $teams->pluck('id')->all());

        $data = $teams->map(fn (Team $t) => $this->teamData($t) + [
            'players' => $rosters[$t->id] ?? [],
        ]);

        return response()->json(['data' => $data]);
    }

    public function game(Game $game): JsonResponse
    {
        $tournament = $game->tournament;
        $this->ensureOwner($tournament);

        $game->load([
            'homeTeam:id,name,short_name,abbreviation',
            'awayTeam:id,name,short_name,abbreviation',
            'battingLines' => fn ($q) => $q->orderBy('batting_order')->orderBy('is_substitute')->orderBy('id'),
            'battingLines.plateAppearances' => fn ($q) => $q->orderBy('inning')->orderBy('sequence'),
            'battingLines.player' => fn ($q) => $q->withTrashed(),
            'pitchingLines.player' => fn ($q) => $q->withTrashed(),
        ]);
        $rosters = $this->rosterPlayers($tournament, [$game->away_team_id, $game->home_team_id]);

        $side = function (Team $team) use ($game, $rosters) {
            // batting_order del servidor = renglón (los cambios cuentan); la app usa turno (1-9)
            // y número de cambio dentro del turno. El renglón va en "row" para corredores y DP.
            $slot = 0;
            $subs = [];
            $batting = $game->battingLines->where('team_id', $team->id)->values()
                ->map(function (GameBattingLine $l) use (&$slot, &$subs) {
                    $isSub = $l->is_substitute && $slot > 0;
                    if (! $isSub) {
                        $slot++;
                    }
                    $line = [
                        'player_id' => $l->player_id,
                        'name' => $l->player ? $this->playerName($l->player) : (string) $l->placeholder,
                        'number' => null,
                        'row' => (int) $l->batting_order,
                        'batting_order' => $slot,
                        'sub_order' => $isSub ? ($subs[$slot] = ($subs[$slot] ?? 0) + 1) : 0,
                        'entered_inning' => $l->entered_inning,
                        'position' => $l->position,
                        // so -> k: nombre que usa la app
                        'k' => (int) $l->so,
                    ];
                    foreach (['pa', 'ab', 'r', 'h', 'doubles', 'triples', 'hr', 'rbi', 'bb', 'hbp', 'sf', 'sh', 'sb', 'lob'] as $stat) {
                        $line[$stat] = (int) $l->{$stat};
                    }
                    $line['plays'] = $l->plateAppearances->map(fn (GamePlateAppearance $pa) => [
                        'inning' => (int) $pa->inning,
                        'sequence' => (int) $pa->sequence,
                        'result' => $pa->result,
                        'notation' => $pa->notation,
                        'rbi' => (int) $pa->rbi,
                        'bases' => (int) $pa->bases,
                        'scored' => (bool) $pa->scored,
                        'out_on_base' => (bool) $pa->out_on_base,
                        'out_type' => $pa->out_type,
                        'out_notation' => $pa->out_notation,
                        // Renglón del bateador en cuyo turno fue el out en base (p. ej. corredor forzado en un FC)
                        'out_during_order' => $pa->out_during_order,
                        'stolen_bases' => $pa->stolen_bases,
                        'dp_runner_order' => $pa->dp_runner_order,
                        'dp_notation' => $pa->dp_notation,
                        'runner_order' => $pa->runner_order,
                        'runner_base' => $pa->runner_base,
                    ])->values();

                    return $line;
                });

            // Lanzadores (abridor primero). Lo que recibieron lo recalcula la app de los turnos del contrario;
            // de aquí solo toma quién es, cuándo entró y lo capturado a mano (ER, lanzamientos y balks)
            $pitching = $game->pitchingLines->where('team_id', $team->id)->values()
                ->map(fn (GamePitchingLine $l) => [
                    'player_id' => $l->player_id,
                    'name' => $l->player ? $this->playerName($l->player) : (string) $l->placeholder,
                    'entered_inning' => $l->entered_inning,
                    'entered_outs' => $l->entered_outs,
                    'er' => $l->er,
                    'pitches' => (int) $l->pitches,
                    'balks' => (int) $l->balks,
                ]);

            return [
                'team' => $this->teamData($team),
                'roster' => $rosters[$team->id] ?? [],
                'batting' => $batting,
                'pitching' => $pitching,
            ];
        };

        return response()->json([
            'data' => $this->gameData($game) + [
                'line_score' => $game->line_score,
                'away' => $side($game->awayTeam),
                'home' => $side($game->homeTeam),
            ],
        ]);
    }

    /**
     * Guarda el scorecard capturado en la app (lineup y jugadas de ambos equipos). Usa la misma
     * validación y los mismos cálculos que la captura Scorecard de la web (BoxscoreController,
     * modo "scorecard"): roster, jugadores repetidos, estadísticas, R, H y carreras por entrada.
     * El lineup del partido se reemplaza completo. Los lanzadores se reemplazan solo si llega "pitching"
     * (las versiones de la app sin lanzadores no lo mandan y se conservan los capturados en la web).
     */
    public function save(Request $request, Game $game): JsonResponse
    {
        $tournament = $game->tournament;
        $this->ensureOwner($tournament);

        $request->merge(['mode' => 'scorecard']);
        app(BoxscoreController::class)->update($request, $tournament, $game);

        return $this->game($game->fresh());
    }

    // ------------------------------------------------------------- fotos
    /**
     * Foto del jugador (ventana Game Stats de la app). Ver PlayerPhoto.
     */
    public function savePhoto(Request $request, Player $player, PlayerPhoto $photos): JsonResponse
    {
        $this->ensureOwner($player);
        $request->validate(['photo' => PlayerPhoto::RULE], [], ['photo' => 'foto']);
        $photos->store($player, $request->file('photo'));

        return response()->json(['player_id' => $player->id, 'photo_url' => $player->photo_url]);
    }

    public function deletePhoto(Player $player, PlayerPhoto $photos): JsonResponse
    {
        $this->ensureOwner($player);
        $photos->delete($player);

        return response()->json(['player_id' => $player->id, 'photo_url' => null]);
    }

    /**
     * Foto de la tarjeta de temporada (vista Temporada del Game Stats de la app). Ver PlayerPhoto.
     */
    public function saveCardPhoto(Request $request, Player $player, PlayerPhoto $photos): JsonResponse
    {
        $this->ensureOwner($player);
        $request->validate(['photo' => PlayerPhoto::RULE], [], ['photo' => 'foto']);
        $photos->store($player, $request->file('photo'), PlayerPhoto::CARD);

        return response()->json(['player_id' => $player->id, 'card_photo_url' => $player->card_photo_url]);
    }

    public function deleteCardPhoto(Player $player, PlayerPhoto $photos): JsonResponse
    {
        $this->ensureOwner($player);
        $photos->delete($player, PlayerPhoto::CARD);

        return response()->json(['player_id' => $player->id, 'card_photo_url' => null]);
    }

    // ------------------------------------------------------------- temporada
    /**
     * Estadísticas de bateo de la temporada (vista Temporada del Game Stats): las mismas de la web
     * (PlayerStatsController), por jugador y equipo, de los partidos con box score capturado hasta hoy.
     */
    public function battingStats(Request $request, Tournament $tournament): JsonResponse
    {
        $this->ensureOwner($tournament);
        $stats = app(PlayerStatsController::class)->stats($request, $tournament);

        return response()->json([
            'date' => $stats['date'],
            'games' => $stats['games'],
            'data' => $stats['players']->map(fn (array $p) => [
                'player_id' => (int) $p['player_id'],
                'team_id' => (int) $p['team']['id'],
                'g' => $p['g'],
                'ab' => $p['ab'],
                'h' => $p['h'],
                'hr' => $p['hr'],
                'rbi' => $p['rbi'],
                'r' => $p['r'],
                'avg' => $p['avg'],
            ])->values(),
        ]);
    }

    // ------------------------------------------------------------- helpers
    /**
     * Rosters del torneo por equipo: team_id => [{player_id, name, number, position}].
     *
     * @param  array<int, int>  $teamIds
     */
    private function rosterPlayers(Tournament $tournament, array $teamIds): array
    {
        $rows = DB::table('tournament_roster_players as r')
            ->join('tournament_team as tt', 'tt.id', '=', 'r.tournament_team_id')
            ->join('players as p', 'p.id', '=', 'r.player_id')
            ->leftJoin('fielding_positions as fp', 'fp.id', '=', 'r.fielding_position_id')
            ->where('r.tournament_id', $tournament->id)
            ->whereIn('tt.team_id', $teamIds)
            ->whereNull('p.deleted_at')
            ->orderBy('p.first_name')
            ->orderBy('p.last_name')
            ->get(['tt.team_id', 'p.id', 'p.first_name', 'p.last_name', 'p.second_last_name', 'fp.code']);

        $rosters = [];
        foreach ($rows as $row) {
            $rosters[$row->team_id][] = [
                'player_id' => (int) $row->id,
                'name' => $this->playerName($row),
                'number' => null,
                'position' => $row->code,
            ];
        }

        return $rosters;
    }

    private function findUser(string $usuario): ?User
    {
        $user = User::where('email', $usuario)->first();
        if ($user) {
            return $user;
        }
        // Por nombre, sólo si no es ambiguo (el nombre no es único)
        $matches = User::where('name', $usuario)->limit(2)->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function userData(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email];
    }

    private function teamData(Team $team): array
    {
        return [
            'id' => $team->id,
            'name' => $team->name,
            'short_name' => $team->short_name,
            'abreviation' => $team->abbreviation,
        ];
    }

    private function gameData(Game $game): array
    {
        $statusNames = [
            'scheduled' => 'Programado', 'in_progress' => 'En juego', 'final' => 'Final',
            'postponed' => 'Pospuesto', 'suspended' => 'Suspendido', 'cancelled' => 'Cancelado',
        ];
        $status = $game->effectiveStatus();

        return [
            'id' => $game->id,
            'tournament_id' => $game->tournament_id,
            'game_number' => $game->game_number,
            'round' => $game->round,
            'matchday' => $game->matchday,
            'game_date' => $game->scheduled_at?->format('Y-m-d H:i'),
            'status' => $status,
            'status_name' => $statusNames[$status] ?? $status,
            'boxscore_mode' => $game->boxscore_mode,
            'away_team' => $this->teamData($game->awayTeam),
            'home_team' => $this->teamData($game->homeTeam),
            'away_runs' => $game->away_score,
            'home_runs' => $game->home_score,
            'away_errors' => $game->away_errors,
            'home_errors' => $game->home_errors,
        ];
    }

    private function playerName(object $p): string
    {
        return trim(implode(' ', array_filter([$p->first_name, $p->last_name, $p->second_last_name])));
    }
}
