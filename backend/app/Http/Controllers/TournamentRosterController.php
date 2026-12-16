<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\HandlesSpreadsheets;
use App\Models\Player;
use App\Models\RosterMovement;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\TournamentRosterPlayer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Roster de un equipo en un torneo: los jugadores que lo componen en esa temporada.
 */
class TournamentRosterController extends Controller
{
    use HandlesSpreadsheets;

    private const PLAYER_COLUMNS = ['players.id', 'players.first_name', 'players.last_name', 'players.second_last_name', 'players.curp', 'players.birthdate'];

    /**
     * Roster del equipo y jugadores disponibles: los activos del propietario del torneo
     * que no están en el roster de ningún equipo del torneo.
     */
    public function index(Tournament $tournament, Team $team)
    {
        $this->rosterOwner($tournament, $team);

        return response()->json($this->payload($tournament, $team));
    }

    public function store(Request $request, Tournament $tournament, Team $team)
    {
        $tournamentTeamId = $this->rosterOwner($tournament, $team);

        $validated = $request->validate([
            'player_ids' => 'required|array|min:1',
            'player_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('players', 'id')->where('user_id', $tournament->user_id)->whereNull('deleted_at'),
                Rule::unique('tournament_roster_players', 'player_id')->where('tournament_id', $tournament->id),
            ],
        ], [
            'player_ids.*.unique' => 'Uno de los jugadores ya está en el roster de un equipo de este torneo.',
        ], [
            'player_ids' => 'jugadores',
            'player_ids.*' => 'jugador',
        ]);

        DB::transaction(function () use ($validated, $tournament, $team, $tournamentTeamId) {
            foreach ($validated['player_ids'] as $playerId) {
                TournamentRosterPlayer::create([
                    'tournament_team_id' => $tournamentTeamId,
                    'tournament_id' => $tournament->id,
                    'player_id' => $playerId,
                ]);
            }
            RosterMovement::recordPlayers($tournament, $team->id, $validated['player_ids'], RosterMovement::ALTA);
        });

        return response()->json($this->payload($tournament, $team), 201);
    }

    // Posición del jugador en el roster (combo Posición); null la quita
    public function update(Request $request, Tournament $tournament, Team $team, int $player)
    {
        $tournamentTeamId = $this->rosterOwner($tournament, $team);

        $validated = $request->validate([
            'fielding_position_id' => 'nullable|integer|exists:fielding_positions,id',
        ], [], ['fielding_position_id' => 'posición']);

        $rosterPlayer = TournamentRosterPlayer::where('tournament_team_id', $tournamentTeamId)->where('player_id', $player)->firstOrFail();
        $rosterPlayer->update(['fielding_position_id' => $validated['fielding_position_id'] ?? null]);

        return response()->json(['player_id' => $player, 'fielding_position_id' => $rosterPlayer->fielding_position_id]);
    }

    /**
     * Quita al jugador del roster (por id, para poder quitar también a uno que ya se eliminó del catálogo)
     * y registra su baja con la fecha y hora. Si la temporada ya empezó es una baja formal; en ambos casos
     * el jugador queda libre para darse de alta en otro equipo del torneo.
     */
    public function destroy(Tournament $tournament, Team $team, int $player)
    {
        $tournamentTeamId = $this->rosterOwner($tournament, $team);

        $movement = DB::transaction(function () use ($tournament, $team, $tournamentTeamId, $player) {
            $rosterPlayer = TournamentRosterPlayer::where('tournament_team_id', $tournamentTeamId)->where('player_id', $player)->firstOrFail();
            $rosterPlayer->delete();

            return RosterMovement::recordPlayers($tournament, $team->id, [$player], RosterMovement::BAJA);
        });

        return response()->json($this->payload($tournament, $team) + ['movement' => $movement]);
    }

    /**
     * Transfiere al jugador a otro equipo del torneo: lo da de baja de este roster y de alta en el del equipo
     * destino, conservando su posición. Es todo o nada, y ambos movimientos quedan en la bitácora.
     */
    public function transfer(Request $request, Tournament $tournament, Team $team, int $player)
    {
        $tournamentTeamId = $this->rosterOwner($tournament, $team);

        $validated = $request->validate([
            'to_team_id' => [
                'required',
                'integer',
                Rule::notIn([$team->id]),
                Rule::exists('tournament_team', 'team_id')->where('tournament_id', $tournament->id),
            ],
        ], [
            'to_team_id.not_in' => 'El jugador ya está en el roster de este equipo.',
            'to_team_id.exists' => 'El equipo destino no está inscrito en este torneo.',
        ], ['to_team_id' => 'equipo destino']);

        $toTeam = Team::findOrFail($validated['to_team_id']);
        $toTournamentTeamId = $this->tournamentTeamId($tournament, $toTeam);

        $movement = DB::transaction(function () use ($tournament, $team, $toTeam, $tournamentTeamId, $toTournamentTeamId, $player) {
            $rosterPlayer = TournamentRosterPlayer::where('tournament_team_id', $tournamentTeamId)
                ->where('player_id', $player)
                ->lockForUpdate()
                ->firstOrFail();
            abort_if(Player::whereKey($player)->doesntExist(), 422, 'El jugador fue eliminado del catálogo: solo se puede dar de baja.');

            // Renglón nuevo (no se actualiza el anterior) para que la fecha de alta sea la del nuevo equipo
            $rosterPlayer->delete();
            TournamentRosterPlayer::create([
                'tournament_team_id' => $toTournamentTeamId,
                'tournament_id' => $tournament->id,
                'player_id' => $player,
                'fielding_position_id' => $rosterPlayer->fielding_position_id,
            ]);

            $baja = RosterMovement::recordPlayers($tournament, $team->id, [$player], RosterMovement::BAJA, 'transferencia');
            RosterMovement::recordPlayers($tournament, $toTeam->id, [$player], RosterMovement::ALTA, 'transferencia');

            return $baja;
        });

        return response()->json($this->payload($tournament, $team) + [
            'movement' => $movement,
            'to_team' => [
                'id' => $toTeam->id,
                'name' => $toTeam->name,
                'roster_count' => TournamentRosterPlayer::where('tournament_team_id', $toTournamentTeamId)->count(),
            ],
        ]);
    }

    /**
     * Vista previa de la carga del roster desde Excel/CSV (la plantilla de jugadores): el jugador se busca por CURP o,
     * con match_by_name, por nombre completo (APELLIDO1, APELLIDO2 y NOMBRE, o NOMBRE_COMPLETO). Sirve también
     * el export de jugadores; las demás columnas se ignoran.
     */
    public function previewImport(Request $request, Tournament $tournament, Team $team)
    {
        $tournamentTeamId = $this->rosterOwner($tournament, $team);
        $byName = $request->boolean('match_by_name');
        $rows = $this->readRosterSpreadsheet($request);

        return response()->json(['rows' => $this->analyzeImport($rows, $tournament, $tournamentTeamId, $byName)]);
    }

    // Agrega al roster los jugadores válidos del archivo; las filas con errores se omiten
    public function import(Request $request, Tournament $tournament, Team $team)
    {
        $tournamentTeamId = $this->rosterOwner($tournament, $team);
        $byName = $request->boolean('match_by_name');
        $rows = $this->readRosterSpreadsheet($request);
        $analysis = $this->analyzeImport($rows, $tournament, $tournamentTeamId, $byName);

        $created = 0;
        $errors = [];

        DB::transaction(function () use ($analysis, $tournament, $team, $tournamentTeamId, &$created, &$errors) {
            $added = [];
            foreach ($analysis as $item) {
                if ($item['errors']) {
                    $errors[] = "Fila {$item['row']}: " . implode(' ', $item['errors']);
                    continue;
                }

                if ($item['action'] === 'create') {
                    TournamentRosterPlayer::create([
                        'tournament_team_id' => $tournamentTeamId,
                        'tournament_id' => $tournament->id,
                        'player_id' => $item['player_id'],
                    ]);
                    $added[] = $item['player_id'];
                    $created++;
                }
            }
            RosterMovement::recordPlayers($tournament, $team->id, $added, RosterMovement::ALTA, 'excel');
        });

        return response()->json([
            'message' => "Carga completada: {$created} " . ($created === 1 ? 'jugador agregado' : 'jugadores agregados') . ' al roster.',
            'created' => $created,
            'updated' => 0,
            'errors' => $errors,
        ] + $this->payload($tournament, $team));
    }

    /**
     * Acepta la plantilla de jugadores (APELLIDO1 | APELLIDO2 | NOMBRE | CURP | ...) o NOMBRE_COMPLETO | CURP.
     * Todas las columnas son opcionales: a la fila que no trae lo necesario (CURP, o el nombre al buscar
     * por nombre) se le marca el error en la vista previa. El nombre completo es "NOMBRE APELLIDO1 APELLIDO2"
     * o, si viene, NOMBRE_COMPLETO.
     */
    private function readRosterSpreadsheet(Request $request): array
    {
        $rows = $this->readSpreadsheet($request, [], [
            'CURP' => 'curp',
            'NOMBRE_COMPLETO' => 'full_name',
            'NOMBRE' => 'first_name',
            'APELLIDO1' => 'last_name',
            'APELLIDO2' => 'second_last_name',
        ]);

        return array_map(fn ($row) => [
            'curp' => $row['curp'],
            'name' => trim((string) $row['full_name']) !== ''
                ? $row['full_name']
                : Str::squish(implode(' ', [$row['first_name'], $row['last_name'], $row['second_last_name']])),
        ], $rows);
    }

    /**
     * Busca a cada jugador entre los del propietario del torneo, por CURP o por nombre completo,
     * y decide: create (se agrega), unchanged (ya está en este roster) o skip (con errores).
     *
     * @return list<array{row: int|string, data: array, player_id: ?int, action: string, errors: string[]}>
     */
    private function analyzeImport(array $rows, Tournament $tournament, int $tournamentTeamId, bool $byName = false): array
    {
        $columns = ['id', 'first_name', 'last_name', 'second_last_name', 'curp', 'is_active'];
        $byFullName = [];
        $byCurp = collect();

        if ($byName) {
            // Cada jugador queda bajo "nombre apellido1 apellido2" y "apellido1 apellido2 nombre"
            $players = Player::ownedBy($tournament->user_id)->get($columns);
            foreach ($players as $player) {
                foreach ([
                    [$player->first_name, $player->last_name, $player->second_last_name],
                    [$player->last_name, $player->second_last_name, $player->first_name],
                ] as $parts) {
                    $byFullName[$this->normalizeName(implode(' ', $parts))][$player->id] = $player;
                }
            }
        } else {
            $curps = collect($rows)->map(fn ($row) => Str::upper(trim((string) $row['curp'])))->unique();
            $players = Player::ownedBy($tournament->user_id)->whereIn('curp', $curps)->get($columns);
            $byCurp = $players->keyBy(fn ($player) => Str::upper($player->curp));
        }

        // Equipo del torneo en cuyo roster está ya cada jugador
        $rostered = DB::table('tournament_roster_players')
            ->join('tournament_team', 'tournament_team.id', '=', 'tournament_roster_players.tournament_team_id')
            ->join('teams', 'teams.id', '=', 'tournament_team.team_id')
            ->where('tournament_roster_players.tournament_id', $tournament->id)
            ->whereIn('tournament_roster_players.player_id', $players->pluck('id'))
            ->get(['tournament_roster_players.player_id', 'tournament_roster_players.tournament_team_id', 'teams.name'])
            ->keyBy('player_id');

        $result = [];
        $seen = [];

        foreach ($rows as $rowNumber => $row) {
            $curp = Str::upper(trim((string) $row['curp']));
            $name = trim((string) $row['name']);
            $errors = [];
            $action = 'create';
            $player = null;

            if ($byName) {
                $matches = $byFullName[$this->normalizeName($name)] ?? [];
                if ($name === '') {
                    $errors[] = 'Falta el nombre (NOMBRE y APELLIDO1).';
                } elseif (! $matches) {
                    $errors[] = 'No existe un jugador con este nombre completo en tu catálogo.';
                } elseif (count($matches) > 1) {
                    $errors[] = 'Hay ' . count($matches) . ' jugadores con este nombre en tu catálogo (#' . implode(', #', array_keys($matches)) . '); usa la CURP para distinguirlos.';
                } else {
                    $player = reset($matches);
                }
            } else {
                $player = $byCurp->get($curp);
                if ($curp === '') {
                    $errors[] = 'Falta la CURP.';
                } elseif (! $player) {
                    $errors[] = 'No existe un jugador con esta CURP en tu catálogo.';
                }
            }

            // Repetido en el archivo: la misma CURP o, por nombre, el mismo jugador
            $key = $byName ? ($player ? "id:{$player->id}" : null) : ($curp !== '' ? $curp : null);
            if ($key !== null && isset($seen[$key])) {
                $errors = [($byName ? 'Jugador repetido' : 'CURP repetida') . " en el archivo (fila {$seen[$key]})."];
            } elseif ($player && ! $player->is_active) {
                $errors[] = 'El jugador está inactivo.';
            } elseif ($player && ($roster = $rostered->get($player->id))) {
                if ((int) $roster->tournament_team_id === $tournamentTeamId) {
                    $action = 'unchanged';
                } else {
                    $errors[] = "Ya está en el roster de {$roster->name} en este torneo.";
                }
            }

            if ($key !== null) {
                $seen[$key] ??= $rowNumber;
            }

            $result[] = [
                'row' => $rowNumber,
                'data' => [
                    'curp' => $player?->curp ?? ($curp ?: null),
                    'name' => $player ? collect([$player->first_name, $player->last_name, $player->second_last_name])->filter()->implode(' ') : ($name ?: null),
                ],
                'player_id' => $player?->id,
                'action' => $errors ? 'skip' : $action,
                'errors' => $errors,
            ];
        }

        return $result;
    }

    // "  José  PÉREZ lópez " -> "jose perez lopez"
    private function normalizeName(string $name): string
    {
        return Str::of($name)->ascii()->lower()->squish()->toString();
    }

    private function payload(Tournament $tournament, Team $team): array
    {
        $tournamentTeamId = $this->tournamentTeamId($tournament, $team);

        $roster = Player::withTrashed()
            ->join('tournament_roster_players', 'tournament_roster_players.player_id', '=', 'players.id')
            ->where('tournament_roster_players.tournament_team_id', $tournamentTeamId)
            ->orderBy('players.first_name')
            ->orderBy('players.last_name')
            ->get([...self::PLAYER_COLUMNS, 'tournament_roster_players.fielding_position_id', 'tournament_roster_players.created_at as added_at']);

        $available = Player::ownedBy($tournament->user_id)
            ->where('is_active', true)
            ->whereNotIn('id', TournamentRosterPlayer::where('tournament_id', $tournament->id)->select('player_id'))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(self::PLAYER_COLUMNS);

        return ['roster' => $roster, 'available' => $available, 'season_started' => $tournament->hasStarted()];
    }

    // El equipo debe estar inscrito en el torneo; devuelve el id de la inscripción
    private function rosterOwner(Tournament $tournament, Team $team): int
    {
        $this->ensureOwner($tournament);

        return $this->tournamentTeamId($tournament, $team);
    }

    private function tournamentTeamId(Tournament $tournament, Team $team): int
    {
        $id = DB::table('tournament_team')->where('tournament_id', $tournament->id)->where('team_id', $team->id)->value('id');
        abort_if($id === null, 404, 'El equipo no está inscrito en este torneo.');

        return $id;
    }
}
