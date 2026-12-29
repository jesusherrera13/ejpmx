<?php

namespace App\Http\Controllers;

use App\Models\Game;
use App\Models\GameBattingLine;
use App\Models\GamePitchingLine;
use App\Models\GamePlateAppearance;
use App\Models\FieldingPosition;
use App\Models\Player;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\TournamentRosterPlayer;
use App\Models\User;
use App\Services\PlayerPhoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * API de la app de escritorio The Perfect Boxscore (/api/boxscore/*).
 *
 * Login con usuario (correo o nombre) y contraseña → token de Sanctum con la habilidad
 * "boxscore". Con él la app lee torneos, partidos, rosters y el box score de cada partido,
 * y guarda el scorecard que se captura en ella (lineup y jugadas) y las fotos de cada jugador (perfil y
 * tarjeta); también da las estadísticas de bateo de la temporada y deja editar y quitar jugadores del
 * roster de un equipo (pestaña Roster).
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
                // Entradas del scorecard guardado: más de 9 con extra innings, menos si se terminó antes
                'innings' => $game->boxscore_mode === 'scorecard' ? (count($game->line_score['away'] ?? []) ?: null) : null,
                // Marcado como Final (no el que se deduce de la fecha): la app lo abre como terminado
                'finished' => $game->status === 'final',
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
     *
     * "innings" son las entradas del partido: 9, más si hay extra innings o menos si se terminó antes.
     * "finished" (botón Terminar de la app) es opcional: true marca el partido como Final aunque no llegue
     * a 9 entradas; false lo reabre si estaba en Final. Sin él, el estado no cambia.
     */
    public function save(Request $request, Game $game): JsonResponse
    {
        $tournament = $game->tournament;
        $this->ensureOwner($tournament);

        $finished = $request->validate(['finished' => 'sometimes|boolean'])['finished'] ?? null;
        $request->merge(['mode' => 'scorecard']);

        DB::transaction(function () use ($request, $tournament, $game, $finished) {
            app(BoxscoreController::class)->update($request, $tournament, $game);

            if ($finished !== null && (bool) $finished) {
                $game->update(['status' => 'final']);
            } elseif ($finished !== null && $game->status === 'final') {
                // Reanudado: el estado vuelve a deducirse del marcador y la fecha
                $game->update(['status' => 'scheduled']);
            }
        });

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

    // ------------------------------------------------------------- roster
    /**
     * Roster del equipo en el torneo (pestaña Roster de la app), con el catálogo de posiciones y si la
     * temporada ya empezó (el torneo tiene al menos un partido: quitar a un jugador es una baja).
     */
    public function teamRoster(Tournament $tournament, Team $team): JsonResponse
    {
        $this->ensureOwner($tournament);
        $tournamentTeamId = $this->tournamentTeamId($tournament, $team);

        return response()->json($this->rosterPayload($tournament, $team, $tournamentTeamId) + [
            'positions' => FieldingPosition::orderBy('sort_order')->get(['id', 'code', 'name', 'name_en']),
        ]);
    }

    /**
     * Edita al jugador desde la pestaña Roster (doble clic): su nombre, CURP y fecha de nacimiento en el
     * catálogo y su posición en el roster. Sólo cambia lo que viene en la petición.
     */
    public function updateRosterPlayer(Request $request, Tournament $tournament, Team $team, int $player): JsonResponse
    {
        $this->ensureOwner($tournament);
        $tournamentTeamId = $this->tournamentTeamId($tournament, $team);
        $rosterPlayer = TournamentRosterPlayer::where('tournament_team_id', $tournamentTeamId)
            ->where('player_id', $player)->firstOrFail();
        $model = Player::withTrashed()->findOrFail($player);

        if ($request->has('curp')) {
            $request->merge(['curp' => $request->filled('curp') ? Str::upper(trim((string) $request->curp)) : null]);
        }
        $validated = $request->validate([
            'first_name' => 'sometimes|required|string|max:100',
            'last_name' => 'sometimes|required|string|max:100',
            'second_last_name' => 'sometimes|nullable|string|max:100',
            'birthdate' => 'sometimes|nullable|date',
            'curp' => ['sometimes', 'nullable', 'alpha_num', 'size:18',
                Rule::unique('players', 'curp')->where('user_id', $model->user_id)->whereNull('deleted_at')->ignore($model->id)],
            'fielding_position_id' => 'sometimes|nullable|integer|exists:fielding_positions,id',
        ], [], [
            'first_name' => 'nombre',
            'last_name' => 'apellido paterno',
            'second_last_name' => 'apellido materno',
            'birthdate' => 'fecha de nacimiento',
            'fielding_position_id' => 'posición',
        ]);

        DB::transaction(function () use ($validated, $model, $rosterPlayer) {
            $playerData = array_intersect_key($validated, array_flip(['first_name', 'last_name', 'second_last_name', 'birthdate', 'curp']));
            if ($playerData) {
                $model->update($playerData);
            }
            if (array_key_exists('fielding_position_id', $validated)) {
                $rosterPlayer->update(['fielding_position_id' => $validated['fielding_position_id']]);
            }
        });

        $entry = collect($this->rosterPayload($tournament, $team, $tournamentTeamId)['data'])
            ->firstWhere('player_id', $player);

        return response()->json(['data' => $entry]);
    }

    /**
     * Quita al jugador del roster (botón Quitar de la pestaña Roster). Usa la misma baja que la web
     * (TournamentRosterController::destroy): queda en la bitácora de movimientos y, si la temporada ya
     * empezó, es una baja formal. Devuelve el roster que queda.
     */
    public function removeRosterPlayer(Tournament $tournament, Team $team, int $player): JsonResponse
    {
        $this->ensureOwner($tournament);
        $tournamentTeamId = $this->tournamentTeamId($tournament, $team);

        $response = app(TournamentRosterController::class)->destroy($tournament, $team, $player);
        $movement = $response->getData(true)['movement'] ?? null;

        return response()->json($this->rosterPayload($tournament, $team, $tournamentTeamId) + [
            'movement' => $movement ? [
                'movement' => $movement['movement'],
                'season_started' => (bool) $movement['season_started'],
                'occurred_at' => $movement['occurred_at'],
            ] : null,
        ]);
    }

    // ------------------------------------------------------------- helpers
    /**
     * Roster de un equipo para la pestaña Roster: {team, season_started, data: [jugador…]}.
     */
    private function rosterPayload(Tournament $tournament, Team $team, int $tournamentTeamId): array
    {
        $rows = DB::table('tournament_roster_players as r')
            ->join('players as p', 'p.id', '=', 'r.player_id')
            ->leftJoin('fielding_positions as fp', 'fp.id', '=', 'r.fielding_position_id')
            ->where('r.tournament_team_id', $tournamentTeamId)
            ->orderBy('p.first_name')
            ->orderBy('p.last_name')
            ->get(['p.id', 'p.first_name', 'p.last_name', 'p.second_last_name', 'p.curp', 'p.birthdate',
                'p.deleted_at', 'r.fielding_position_id', 'fp.code', 'r.created_at']);

        return [
            'team' => $this->teamData($team),
            'season_started' => $tournament->hasStarted(),
            'data' => $rows->map(fn ($row) => [
                'player_id' => (int) $row->id,
                'name' => $this->playerName($row),
                'first_name' => $row->first_name,
                'last_name' => $row->last_name,
                'second_last_name' => $row->second_last_name,
                'curp' => $row->curp,
                'birthdate' => $row->birthdate ? substr((string) $row->birthdate, 0, 10) : null,
                'position_id' => $row->fielding_position_id === null ? null : (int) $row->fielding_position_id,
                'position' => $row->code,
                'added_at' => $row->created_at,
                // Jugador eliminado del catálogo: sigue en el roster hasta que se quite
                'deleted' => $row->deleted_at !== null,
            ])->values()->all(),
        ];
    }

    // El equipo debe estar inscrito en el torneo; devuelve el id de la inscripción
    private function tournamentTeamId(Tournament $tournament, Team $team): int
    {
        $id = DB::table('tournament_team')->where('tournament_id', $tournament->id)->where('team_id', $team->id)->value('id');
        abort_if($id === null, 404, 'El equipo no está inscrito en este torneo.');

        return (int) $id;
    }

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
