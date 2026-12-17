<?php

namespace App\Http\Controllers;

use App\Models\Game;
use App\Models\GameBattingLine;
use App\Models\GamePitchingLine;
use App\Models\GamePlateAppearance;
use App\Models\Player;
use App\Models\Tournament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Captura del box score de un partido en cinco modalidades:
 *  - score: marcador final por equipo (R H E)
 *  - linescore: R H E y carreras por entrada
 *  - batting: R H E y bateo por jugador (AB H R RBI SO)
 *  - batting_full: bateo detallado (PA AB H 1B 2B 3B HR R RBI BB IBB HBP SF SH SO KS KC E);
 *    R y H del equipo son la suma de su lineup
 *  - scorecard: la jugada de cada turno en su entrada; de ahí se calculan el bateo de cada
 *    jugador (salvo E), las carreras por entrada y R y H del equipo, con las reglas de The Perfect
 *    Boxscore (DP = out del bateador + el del corredor indicado, FC sin out del bateador, PK, pisa y
 *    corre, bases robadas y LOB del jugador = veces que se quedó en base)
 * Cada modalidad guarda solo su sección; lo capturado en las demás se conserva.
 * Los turnos del scorecard viajan con el lineup, así que se conservan al guardar en Bateo.
 */
class BoxscoreController extends Controller
{
    // Posiciones defensivas del lineup (PH bateador emergente, PR corredor emergente)
    public const POSITIONS = ['P', 'C', '1B', '2B', '3B', 'SS', 'LF', 'CF', 'RF', 'DH', 'PH', 'PR'];

    // Titulares por equipo en el lineup
    public const MAX_STARTERS = 9;

    public function show(Tournament $tournament, Game $game)
    {
        $this->ensureGame($tournament, $game);

        return response()->json($this->payload($tournament, $game));
    }

    public function update(Request $request, Tournament $tournament, Game $game)
    {
        $this->ensureGame($tournament, $game);

        $mode = $request->validate(['mode' => ['required', Rule::in(Game::BOXSCORE_MODES)]])['mode'];
        $stat = 'required|integer|min:0|max:999';

        $rules = [
            'away_score' => $stat,
            'home_score' => $stat,
            'away_hits' => $stat,
            'home_hits' => $stat,
            'away_errors' => $stat,
            'home_errors' => $stat,
            // Dejados en base; en el scorecard llegan calculados de los turnos
            'away_lob' => 'nullable|integer|min:0|max:999',
            'home_lob' => 'nullable|integer|min:0|max:999',
        ];

        if ($mode === 'linescore') {
            $rules += [
                'line_score' => 'required|array',
                'line_score.away' => 'required|array|min:1|max:30',
                'line_score.away.*' => 'required|integer|min:0|max:99',
                'line_score.home' => 'required|array|min:1|max:30',
                // null: el local no batea la última entrada si ya va ganando
                'line_score.home.*' => 'nullable|integer|min:0|max:99',
            ];
        }

        if ($mode === 'scorecard') {
            $rules['innings'] = 'required|integer|min:1|max:30';
            // Lanzadores (opcional: si no llega se conservan los guardados). Lo que sale del scorecard llega
            // calculado de los turnos del equipo contrario; ER (null = igual a R), lanzamientos y balks, a mano
            $rules += [
                'pitching' => 'sometimes|array',
                'pitching.*.team_id' => ['required', 'integer', Rule::in([$game->away_team_id, $game->home_team_id])],
                'pitching.*.player_id' => ['nullable', 'required_without:pitching.*.placeholder', 'integer', Rule::in(Player::ownedBy($tournament->user_id)->pluck('id')->all())],
                'pitching.*.placeholder' => 'nullable|string|max:40',
                'pitching.*.entered_inning' => 'nullable|integer|min:1|max:30',
                'pitching.*.entered_outs' => 'nullable|integer|min:0|max:2',
                'pitching.*.er' => 'nullable|integer|min:0|max:999',
            ];
            foreach ([...GamePitchingLine::STATS, ...GamePitchingLine::MANUAL] as $column) {
                $rules["pitching.*.{$column}"] = 'nullable|integer|min:0|max:999';
            }
        }

        if (in_array($mode, ['batting', 'batting_full', 'scorecard'], true)) {
            $playerIds = Player::ownedBy($tournament->user_id)->pluck('id')->all();
            $rules += [
                'batting' => 'present|array',
                'batting.*.team_id' => ['required', 'integer', Rule::in([$game->away_team_id, $game->home_team_id])],
                // Sin jugador todavía, el renglón lleva un nombre provisional ("Bateador 3") para asignarlo después
                'batting.*.player_id' => ['nullable', 'required_without:batting.*.placeholder', 'integer', 'distinct', Rule::in($playerIds)],
                'batting.*.placeholder' => 'nullable|string|max:40',
                'batting.*.position' => ['nullable', Rule::in(self::POSITIONS)],
                'batting.*.is_substitute' => 'boolean',
                'batting.*.entered_inning' => 'nullable|integer|min:1|max:30',
                'batting.*.plate_appearances' => 'nullable|array',
                'batting.*.plate_appearances.*.inning' => 'required|integer|min:1|max:30',
                'batting.*.plate_appearances.*.result' => ['required', Rule::in(array_keys(GamePlateAppearance::RESULTS))],
                'batting.*.plate_appearances.*.notation' => 'nullable|string|max:20',
                'batting.*.plate_appearances.*.rbi' => 'nullable|integer|min:0|max:4',
                'batting.*.plate_appearances.*.scored' => 'boolean',
                'batting.*.plate_appearances.*.bases' => 'nullable|integer|min:0|max:4',
                'batting.*.plate_appearances.*.out_on_base' => 'boolean',
                'batting.*.plate_appearances.*.out_notation' => 'nullable|string|max:20',
                'batting.*.plate_appearances.*.out_during_order' => 'nullable|integer|min:1|max:99',
                'batting.*.plate_appearances.*.out_type' => ['nullable', Rule::in(GamePlateAppearance::OUT_TYPES)],
                'batting.*.plate_appearances.*.stolen_bases' => 'nullable|array|max:3',
                // Sin 'distinct': compara las jugadas de todo el partido y rechazaría que dos corredores roben la misma
                // base. Las repetidas en una misma jugada se quitan al guardar
                'batting.*.plate_appearances.*.stolen_bases.*' => ['integer', Rule::in(GamePlateAppearance::STEALABLE)],
                'batting.*.plate_appearances.*.dp_runner_order' => 'nullable|integer|min:1|max:99',
                'batting.*.plate_appearances.*.dp_notation' => 'nullable|string|max:20',
                'batting.*.plate_appearances.*.runner_order' => 'nullable|integer|min:1|max:99',
                'batting.*.plate_appearances.*.runner_base' => 'nullable|integer|min:1|max:3',
            ];
            foreach (GameBattingLine::STATS as $column) {
                $rules["batting.*.{$column}"] = 'nullable|integer|min:0|max:99';
            }
        }

        $validated = $request->validate($rules, [
            'batting.*.player_id.distinct' => 'Un jugador aparece más de una vez en el lineup.',
            'batting.*.player_id.in' => 'El jugador seleccionado no existe en el catálogo.',
            'batting.*.player_id.required_without' => 'Cada renglón del lineup necesita un jugador o un nombre provisional.',
        ], [
            'away_score' => 'carreras del visitante',
            'home_score' => 'carreras del local',
            'away_hits' => 'hits del visitante',
            'home_hits' => 'hits del local',
            'away_errors' => 'errores del visitante',
            'home_errors' => 'errores del local',
            'away_lob' => 'dejados en base del visitante',
            'home_lob' => 'dejados en base del local',
            'line_score.away' => 'carreras por entrada del visitante',
            'line_score.home' => 'carreras por entrada del local',
            'batting.*.player_id' => 'jugador',
            'batting.*.plate_appearances.*.result' => 'jugada',
            'batting.*.plate_appearances.*.rbi' => 'carreras impulsadas',
        ]);

        if ($mode === 'linescore' && count($validated['line_score']['away']) !== count($validated['line_score']['home'])) {
            throw ValidationException::withMessages(['line_score' => 'Ambos equipos deben tener el mismo número de entradas.']);
        }

        // Cada jugador del lineup debe estar en el roster de su equipo en el torneo
        // (se respetan los que ya estaban guardados en el lineup de este partido)
        if (isset($validated['batting'])) {
            $allowed = $this->rosters($tournament, $game);
            foreach ($game->battingLines()->whereNotNull('player_id')->get(['team_id', 'player_id']) as $saved) {
                $allowed[(int) $saved->team_id][] = (int) $saved->player_id;
            }

            foreach ($validated['batting'] as $line) {
                // Con home run el bateador se impulsa al menos a sí mismo
                foreach ($line['plate_appearances'] ?? [] as $appearance) {
                    if ($appearance['result'] === 'HR' && (int) ($appearance['rbi'] ?? 0) < 1) {
                        throw ValidationException::withMessages(['batting' => 'Un home run debe tener al menos 1 carrera impulsada.']);
                    }
                }

                if (! empty($line['player_id']) && ! in_array((int) $line['player_id'], $allowed[(int) $line['team_id']] ?? [], true)) {
                    $team = $line['team_id'] === $game->away_team_id ? $game->awayTeam : $game->homeTeam;
                    throw ValidationException::withMessages(['batting' => "Hay jugadores que no están en el roster de {$team->name}."]);
                }
            }
        }

        // Lanzadores: del roster de su equipo (o ya guardados en este partido); un jugador una sola vez por equipo.
        // El abridor no lleva entrada; cada relevista, la entrada y los outs que había cuando entró
        $pitchingLines = null;
        if (isset($validated['pitching'])) {
            $allowedPitchers = $this->rosters($tournament, $game);
            foreach ($game->pitchingLines()->whereNotNull('player_id')->get(['team_id', 'player_id']) as $saved) {
                $allowedPitchers[(int) $saved->team_id][] = (int) $saved->player_id;
            }

            $pitchingLines = [];
            $pitchingOrder = [];
            $seen = [];
            foreach ($validated['pitching'] as $line) {
                $teamId = (int) $line['team_id'];
                $playerId = $line['player_id'] ?? null;
                $team = $teamId === $game->away_team_id ? $game->awayTeam : $game->homeTeam;
                if ($playerId && ! in_array((int) $playerId, $allowedPitchers[$teamId] ?? [], true)) {
                    throw ValidationException::withMessages(['pitching' => "Hay lanzadores que no están en el roster de {$team->name}."]);
                }
                if ($playerId && isset($seen[$teamId][$playerId])) {
                    throw ValidationException::withMessages(['pitching' => "Un lanzador aparece más de una vez en {$team->name}."]);
                }
                $seen[$teamId][$playerId] = true;

                $pitchingOrder[$teamId] = ($pitchingOrder[$teamId] ?? 0) + 1;
                $isStarter = $pitchingOrder[$teamId] === 1;
                $row = [
                    'team_id' => $teamId,
                    'player_id' => $playerId,
                    'placeholder' => $playerId ? null : $line['placeholder'],
                    'pitching_order' => $pitchingOrder[$teamId],
                    'entered_inning' => $isStarter ? null : ($line['entered_inning'] ?? null),
                    'entered_outs' => $isStarter ? null : (int) ($line['entered_outs'] ?? 0),
                    'er' => isset($line['er']) ? (int) $line['er'] : null,
                ];
                foreach ([...GamePitchingLine::STATS, ...GamePitchingLine::MANUAL] as $column) {
                    $row[$column] = (int) ($line[$column] ?? 0);
                }
                $pitchingLines[] = $row;
            }
        }

        $score = collect($validated)->only([
            'away_score', 'home_score', 'away_hits', 'home_hits', 'away_errors', 'home_errors', 'away_lob', 'home_lob',
        ])->all();

        // El lineup se reemplaza completo; el orden al bat es el orden en que llega por equipo
        $lines = [];
        $order = [];
        foreach ($validated['batting'] ?? [] as $line) {
            $teamId = $line['team_id'];
            $stats = [];
            foreach (GameBattingLine::STATS as $column) {
                $stats[$column] = (int) ($line[$column] ?? 0);
            }

            $appearances = [];
            foreach ($line['plate_appearances'] ?? [] as $appearance) {
                if ($mode === 'scorecard' && $appearance['inning'] > $validated['innings']) {
                    throw ValidationException::withMessages(['innings' => 'Hay turnos capturados en entradas que ya no están en el scorecard.']);
                }

                // Base a la que llegó (4 = home); con home run siempre llega y si fue out no se embasó
                $reaches = in_array($appearance['result'], GamePlateAppearance::REACHES, true);
                // Robos: solo si se embasó (si fue out no corrió las bases); el robo lo deja al menos en esa base
                $steals = $reaches ? array_values(array_intersect(GamePlateAppearance::STEALABLE, $appearance['stolen_bases'] ?? [])) : [];
                $bases = match (true) {
                    $appearance['result'] === 'HR' => 4,
                    ! $reaches => 0,
                    default => max((int) ($appearance['bases'] ?? (empty($appearance['scored']) ? 0 : 4)), $steals ? max($steals) : 0),
                };
                // Out del corredor en un doble play: deja de estar en base (no anota ni queda LOB)
                $dpNotation = $bases > 0 && $bases < 4 ? ($appearance['dp_notation'] ?? null) : null;
                // Corredor emergente: entra en una base a la que llegó el bateador (sin home run, que no corre)
                $runnerBase = (int) ($appearance['runner_base'] ?? 0);
                $hasRunner = $appearance['result'] !== 'HR' && ! empty($appearance['runner_order'])
                    && $runnerBase >= 1 && $runnerBase <= min($bases, 3);

                $appearances[] = [
                    'inning' => $appearance['inning'],
                    'result' => $appearance['result'],
                    'notation' => $appearance['notation'] ?? null,
                    'rbi' => (int) ($appearance['rbi'] ?? 0),
                    'bases' => $bases,
                    // Llegar a home es anotar carrera
                    'scored' => $bases === 4,
                    // Solo un corredor que se quedó en las bases puede ser puesto out después
                    'out_on_base' => $outOnBase = $bases > 0 && $bases < 4 && ! empty($appearance['out_on_base']),
                    'out_notation' => $outOnBase ? ($appearance['out_notation'] ?? null) : null,
                    'out_during_order' => $outOnBase ? ($appearance['out_during_order'] ?? null) : null,
                    'out_type' => $outOnBase ? ($appearance['out_type'] ?? null) : null,
                    'stolen_bases' => $steals ? implode(',', $steals) : null,
                    // Solo el DP del bateador indica qué corredor fue el otro out
                    'dp_runner_order' => $appearance['result'] === 'DP' ? ($appearance['dp_runner_order'] ?? null) : null,
                    'dp_notation' => $outOnBase ? null : $dpNotation,
                    'runner_order' => $hasRunner ? (int) $appearance['runner_order'] : null,
                    'runner_base' => $hasRunner ? $runnerBase : null,
                ];
            }

            // En el scorecard el bateo sale de los turnos; los errores (defensivos) se capturan aparte
            // y el LOB llega calculado del orden de los turnos
            if ($mode === 'scorecard') {
                $stats = GamePlateAppearance::stats($appearances) + ['lob' => $stats['lob'], 'e' => $stats['e']];
            }

            // Sin apariciones al plato capturadas se toman los turnos al bat
            if ($stats['pa'] === 0) {
                $stats['pa'] = $stats['ab'];
            }

            // En la modalidad detallada H y SO se derivan de su desglose
            if ($mode === 'batting_full') {
                $stats['h'] = $stats['singles'] + $stats['doubles'] + $stats['triples'] + $stats['hr'];
                $stats['so'] = $stats['so_swinging'] + $stats['so_looking'];
            }

            $order[$teamId] = ($order[$teamId] ?? 0) + 1;
            // El primer bateador de cada equipo siempre es titular
            $isSubstitute = $order[$teamId] > 1 && ! empty($line['is_substitute']);

            // En el scorecard el cambio que ya bateó necesita su entrada para saber desde cuándo batea en ese
            // turno; sin turnos es un jugador de la banca que aún no entra
            if ($mode === 'scorecard' && $isSubstitute && $appearances && empty($line['entered_inning'])) {
                throw ValidationException::withMessages(['batting' => 'Indica en qué entrada entró cada jugador marcado como cambio.']);
            }

            $lines[] = [
                'team_id' => $teamId,
                'player_id' => $line['player_id'] ?? null,
                // Al asignar al jugador real el nombre provisional ya no hace falta
                'placeholder' => empty($line['player_id']) ? $line['placeholder'] : null,
                'batting_order' => $order[$teamId],
                'is_substitute' => $isSubstitute,
                'entered_inning' => $isSubstitute ? ($line['entered_inning'] ?? null) : null,
                'position' => $line['position'] ?? null,
                'plate_appearances' => $appearances,
            ] + $stats;
        }

        // Un lineup tiene a lo más 9 titulares; los demás entran como cambio
        foreach ([$game->away_team_id => $game->awayTeam, $game->home_team_id => $game->homeTeam] as $teamId => $team) {
            $starters = collect($lines)->where('team_id', $teamId)->where('is_substitute', false)->count();
            if ($starters > self::MAX_STARTERS) {
                throw ValidationException::withMessages(['batting' => "{$team->name} tiene {$starters} titulares y solo puede tener ".self::MAX_STARTERS.'. Marca como cambio o quita a los que sobran.']);
            }
        }

        // Corredor emergente: la carrera, los robos posteriores y el revire del turno son del corredor
        // (renglón runner_order de su equipo). Si ese renglón no existe, el turno se queda sin corredor
        if ($mode === 'scorecard') {
            $byOrder = [];
            foreach ($lines as $index => $line) {
                $byOrder[$line['team_id']][$line['batting_order']] = $index;
            }
            foreach ($lines as $index => $line) {
                foreach ($line['plate_appearances'] as $playIndex => $appearance) {
                    if ($appearance['runner_order'] === null) {
                        continue;
                    }
                    $runnerIndex = $byOrder[$line['team_id']][$appearance['runner_order']] ?? null;
                    if ($runnerIndex === null || $runnerIndex === $index) {
                        // Sin corredor válido, lo que le tocaba al corredor vuelve al bateador
                        $lines[$index]['plate_appearances'][$playIndex]['runner_order'] = null;
                        $lines[$index]['plate_appearances'][$playIndex]['runner_base'] = null;
                        $runnerIndex = $index;
                    }
                    foreach (GamePlateAppearance::runnerStats($appearance) as $key => $value) {
                        $lines[$runnerIndex][$key] += $value;
                    }
                }
            }
        }

        // En el scorecard las carreras por entrada, R y H del equipo salen de los turnos
        if ($mode === 'scorecard') {
            $validated['line_score'] = [];
            foreach (['away' => $game->away_team_id, 'home' => $game->home_team_id] as $side => $teamId) {
                $teamLines = collect($lines)->where('team_id', $teamId);
                $teamAppearances = $teamLines->flatMap(fn ($line) => $line['plate_appearances']);

                $innings = [];
                for ($inning = 1; $inning <= $validated['innings']; $inning++) {
                    $inningAppearances = $teamAppearances->where('inning', $inning);
                    // null: entrada sin turnos capturados ("–"; X si es la última del local)
                    $innings[] = $inningAppearances->isEmpty()
                        ? null
                        : $inningAppearances->where('scored', true)->count();
                }

                $validated['line_score'][$side] = $innings;
                $score["{$side}_score"] = $teamLines->sum('r');
                $score["{$side}_hits"] = $teamLines->sum('h');
            }
        }

        // En la modalidad detallada, las carreras y hits del equipo son la suma de su lineup
        if ($mode === 'batting_full') {
            foreach (['away' => $game->away_team_id, 'home' => $game->home_team_id] as $side => $teamId) {
                $teamLines = collect($lines)->where('team_id', $teamId);
                if ($teamLines->isNotEmpty()) {
                    $score["{$side}_score"] = $teamLines->sum('r');
                    $score["{$side}_hits"] = $teamLines->sum('h');
                }
            }
        }

        DB::transaction(function () use ($game, $mode, $validated, $score, $lines, $pitchingLines) {
            $game->update($score + [
                'boxscore_mode' => $mode,
            ] + (in_array($mode, ['linescore', 'scorecard'], true) ? ['line_score' => $validated['line_score']] : []));

            // Los lanzadores se reemplazan completos (solo si llegaron)
            if ($pitchingLines !== null) {
                $game->pitchingLines()->delete();
                foreach ($pitchingLines as $pitchingLine) {
                    $game->pitchingLines()->create($pitchingLine);
                }
            }

            if (! isset($validated['batting'])) {
                return;
            }

            // Al borrar el lineup se borran también sus turnos (cascade)
            $game->battingLines()->delete();
            foreach ($lines as $line) {
                $appearances = $line['plate_appearances'];
                unset($line['plate_appearances']);

                $sequence = [];
                $game->battingLines()->create($line)->plateAppearances()->createMany(
                    array_map(function ($appearance) use (&$sequence) {
                        $sequence[$appearance['inning']] = ($sequence[$appearance['inning']] ?? 0) + 1;

                        return $appearance + ['sequence' => $sequence[$appearance['inning']]];
                    }, $appearances)
                );
            }
        });

        return response()->json($this->payload($tournament, $game->fresh()));
    }

    /**
     * Partido con su box score y los jugadores disponibles para el lineup
     * (los del propietario del torneo).
     */
    private function payload(Tournament $tournament, Game $game): array
    {
        $game->load([
            'homeTeam:id,name,short_name,abbreviation',
            'awayTeam:id,name,short_name,abbreviation',
            'battingLines.plateAppearances',
            'pitchingLines',
        ]);

        $rosters = $this->rosters($tournament, $game);

        // Jugadores de los rosters de ambos equipos y los que ya están en el lineup o entre los lanzadores
        $players = Player::withTrashed()
            ->whereIn('id', collect($rosters)->flatten()
                ->merge($game->battingLines->pluck('player_id'))
                ->merge($game->pitchingLines->pluck('player_id'))
                ->filter()->unique())
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'first_name', 'last_name', 'second_last_name', 'photo', 'card_photo']);

        return [
            'game' => $game,
            'players' => $players,
            // team_id => ids de los jugadores de su roster
            'rosters' => (object) $rosters,
            'positions' => self::POSITIONS,
        ];
    }

    /**
     * Roster en el torneo de los dos equipos del partido.
     *
     * @return array<int, array<int, int>> team_id => ids de jugadores
     */
    private function rosters(Tournament $tournament, Game $game): array
    {
        $rosters = [$game->away_team_id => [], $game->home_team_id => []];

        $rows = DB::table('tournament_roster_players')
            ->join('tournament_team', 'tournament_team.id', '=', 'tournament_roster_players.tournament_team_id')
            ->where('tournament_roster_players.tournament_id', $tournament->id)
            ->whereIn('tournament_team.team_id', array_keys($rosters))
            ->get(['tournament_team.team_id', 'tournament_roster_players.player_id']);

        foreach ($rows as $row) {
            $rosters[$row->team_id][] = (int) $row->player_id;
        }

        return $rosters;
    }

    private function ensureGame(Tournament $tournament, Game $game): void
    {
        $this->ensureOwner($tournament);
        abort_unless($game->tournament_id === $tournament->id, 404);
    }
}
