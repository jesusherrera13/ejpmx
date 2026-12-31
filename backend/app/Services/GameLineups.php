<?php

namespace App\Services;

use App\Models\Game;
use App\Models\GameBattingLine;
use App\Models\GamePitchingLine;
use App\Models\GamePlateAppearance;
use App\Models\Player;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lineups de un partido para el portal y, si está en juego con scorecard, quién está al bat, quién está
 * en espera (on deck), quién le sigue y a qué lanzador enfrentan, como el Gameday de MLB.
 *
 * El turno no se guarda: se deduce recorriendo las jugadas capturadas con las mismas reglas del scorecard de
 * la web (turnSequence en BoxscoreEditor.vue). Si cambia una, hay que cambiar la otra.
 */
class GameLineups
{
    private const SIDES = ['away', 'home'];

    /**
     * AVG de cada jugador o equipo en el torneo (H / AB de todos sus partidos) hasta un día, inclusive: [id => AVG].
     * No trae a los que aún no tienen turnos oficiales.
     *
     * @param  'player_id'|'team_id'  $by
     * @return array<int, float>
     */
    public function seasonAverages(int $tournamentId, string $date, string $by, Collection $ids): array
    {
        return DB::table('game_batting_lines')
            ->join('games', 'games.id', '=', 'game_batting_lines.game_id')
            ->where('games.tournament_id', $tournamentId)
            ->where('games.scheduled_at', '<=', "{$date} 23:59:59")
            ->whereIn("game_batting_lines.{$by}", $ids->filter()->unique()->values())
            ->groupBy("game_batting_lines.{$by}")
            ->selectRaw("game_batting_lines.{$by} as id, SUM(game_batting_lines.h) as h, SUM(game_batting_lines.ab) as ab")
            ->get()
            ->filter(fn ($row) => $row->ab > 0)
            ->mapWithKeys(fn ($row) => [(int) $row->id => round($row->h / $row->ab, 3)])
            ->all();
    }

    /**
     * Espera cargadas battingLines.player, battingLines.plateAppearances y pitchingLines.player.
     *
     * @param  array<int, float>  $averages  AVG de la temporada por jugador (ver seasonAverages)
     * @param  array<int, float>  $teamAverages  AVG de la temporada por equipo
     * @return array{live: ?array, away: array, home: array, team_avg: array{away: ?float, home: ?float}, scoring: array, pitching: array{away: array, home: array}}
     */
    public function present(Game $game, array $averages, array $teamAverages): array
    {
        $teamIds = ['away' => $game->away_team_id, 'home' => $game->home_team_id];
        $slots = $sequences = [];
        foreach (self::SIDES as $side) {
            $slots[$side] = $this->slots($game->battingLines->where('team_id', $teamIds[$side]));
            $sequences[$side] = $this->sequence($slots[$side]);
        }

        $live = $this->live($game, $slots, $sequences);
        $result = ['live' => $live ? collect($live)->except('turns')->all() : null];
        foreach (self::SIDES as $side) {
            $turns = $live && $live['batting'] === $side ? $live['turns'] : [];
            $result[$side] = $this->rows($slots[$side], $turns, $averages);
        }
        $result['team_avg'] = array_map(fn ($teamId) => $teamAverages[$teamId] ?? null, $teamIds);
        $result['scoring'] = $game->boxscore_mode === 'scorecard' ? $this->scoring($slots, $sequences) : [];
        $result['pitching'] = array_map(fn ($teamId) => $this->pitchingRows($game, $teamId), $teamIds);
        if ($live) {
            $fielding = $live['batting'] === 'away' ? 'home' : 'away';
            $result['live']['pitcher'] = $this->pitcher($game, $teamIds[$fielding], $live['inning'], $live['outs'], $result[$fielding]);
        }

        return $result;
    }

    /**
     * Entrada, mitad y outs del partido, y los renglones del lineup que batean: [renglón => at_bat|on_deck|in_hole].
     * null si no está en juego, no se captura turno por turno o ya solo falta marcarlo como final.
     */
    private function live(Game $game, array $slots, array $sequences): ?array
    {
        if ($game->effectiveStatus() !== 'in_progress' || $game->boxscore_mode !== 'scorecard' || ! ($slots['away'] || $slots['home'])) {
            return null;
        }

        // Entradas que se cerraron a mano sin 3 outs (no se guarda): se nota porque el otro equipo ya bateó después
        ['away' => $away, 'home' => $home] = $sequences;
        if ($home['last'] >= $away['inning']) {
            $away = ['inning' => $home['last'] + 1, 'outs' => 0] + $away;
        }
        if ($away['last'] > $home['inning']) {
            $home = ['inning' => $away['last'], 'outs' => 0] + $home;
        }

        // Batea el visitante hasta que termina su mitad de la entrada
        $batting = $away['inning'] > $home['inning'] ? 'home' : 'away';
        $current = $batting === 'home' ? $home : $away;

        // Ya se jugaron las entradas y hay ganador (o el local no necesita batear la última)
        $innings = count($game->line_score['away'] ?? []);
        $lead = (int) $game->home_score - (int) $game->away_score;
        if ($innings > 0 && (($current['inning'] > $innings && $lead !== 0)
            || ($current['inning'] === $innings && $batting === 'home' && $lead > 0))) {
            return null;
        }

        $turns = [];
        $count = count($slots[$batting]);
        foreach (['at_bat', 'on_deck', 'in_hole'] as $offset => $turn) {
            // Con un lineup de menos de 3 turnos no se repite al mismo bateador
            if ($offset < $count) {
                $slot = $slots[$batting][($current['slot'] + $offset) % $count];
                $turns[$this->batterFor($slot, $current['inning'], $current['used'])['row']] = $turn;
            }
        }

        return [
            'inning' => $current['inning'],
            'half' => $batting === 'away' ? 'top' : 'bottom',
            'outs' => $current['outs'],
            'batting' => $batting,
            'turns' => $turns,
        ];
    }

    /**
     * Quién lanza: el último relevista que ya entró (entrada y outs) o el abridor, como pitcherAt en
     * BoxscoreEditor.vue. Sin lanzadores capturados, el del lineup con posición P. null si no se sabe.
     *
     * @return array{player_id: ?int, name: string, photo_url: ?string}|null
     */
    private function pitcher(Game $game, int $teamId, int $inning, int $outs, array $lineup): ?array
    {
        $lines = $game->pitchingLines->where('team_id', $teamId)->sortBy('pitching_order')->values();
        if ($lines->isEmpty()) {
            $line = collect($lineup)->last(fn ($row) => $row['position'] === 'P' && ! $row['replaced']);

            return $line && $line['name'] !== '' ? collect($line)->only(['player_id', 'name', 'photo_url'])->all() : null;
        }

        /** @var GamePitchingLine $current */
        $current = $lines->last(fn (GamePitchingLine $line, int $index) => $index === 0
            || ($line->entered_inning && $line->entered_inning * 3 + (int) $line->entered_outs <= $inning * 3 + $outs));
        $name = $this->playerName($current->player, $current->placeholder);

        return $name === '' ? null : [
            'player_id' => $current->player_id,
            'name' => $name,
            'photo_url' => $current->player?->photo_url,
        ];
    }

    /**
     * Lo que lleva cada lanzador que ya trabajó en el partido.
     */
    private function pitchingRows(Game $game, int $teamId): array
    {
        return $game->pitchingLines->where('team_id', $teamId)->sortBy('pitching_order')
            ->filter(fn (GamePitchingLine $line) => $line->outs > 0 || $line->h > 0 || $line->bb > 0 || $line->hbp > 0 || $line->r > 0)
            ->map(fn (GamePitchingLine $line) => [
                'name' => $this->playerName($line->player, $line->placeholder),
                'outs' => (int) $line->outs,
                'h' => (int) $line->h,
                'r' => (int) $line->r,
                'bb' => (int) $line->bb,
                'so' => (int) $line->so,
            ])->values()->all();
    }

    /**
     * Jugadas en que entraron carreras, por media entrada y en el orden del partido, con el marcador al terminarla.
     *
     * @return array<int, array{inning: int, half: 'top'|'bottom', away: int, home: int, plays: array, unbatted: array{runs: int, names: string[]}}>
     */
    private function scoring(array $slots, array $sequences): array
    {
        $names = $turns = [];
        foreach (self::SIDES as $side) {
            $entries = collect($slots[$side])->flatten(1);
            $names[$side] = $entries->mapWithKeys(fn ($entry) => [
                $entry['row'] => $this->playerName($entry['line']->player, $entry['line']->placeholder),
            ])->all();
            // Las jugadas que no cuadran con el orden al bat van al final de su entrada
            $used = $sequences[$side]['used'];
            $rest = $entries->flatMap(fn ($entry) => $entry['plays'])->reject(fn ($play) => isset($used[$play['key']]));
            $turns[$side] = collect($sequences[$side]['turns'])->concat($rest)->groupBy('inning');
        }

        $score = ['away' => 0, 'home' => 0];
        $halves = [];
        $last = max($sequences['away']['last'], $sequences['home']['last']);
        for ($inning = 1; $inning <= $last; $inning++) {
            foreach (self::SIDES as $side) {
                $plays = $turns[$side]->get($inning, collect())->values();
                $runs = $plays->where('scored', true)->count();
                if ($runs === 0 && $plays->sum('rbi') === 0) {
                    continue;
                }
                $score[$side] += $runs;
                $halves[] = ['inning' => $inning, 'half' => $side === 'away' ? 'top' : 'bottom']
                    + $score + $this->scoringPlays($plays, $names[$side]);
            }
        }

        return $halves;
    }

    /**
     * Quién impulsó y quién anotó en cada turno de la entrada. El scorecard guarda quién anotó, pero no en el turno
     * de quién: se deduce porque los corredores anotan en el orden en que se embasaron. Si hubo carreras sin impulsada
     * (wild pitch, error...) y no se puede saber cuáles son, los nombres se omiten (scorers null) en lugar de adivinar.
     */
    private function scoringPlays(Collection $plays, array $names): array
    {
        // Quien anotó: el corredor emergente, si lo hubo
        $name = fn (array $play) => $names[$play['runner'] ?: $play['row']] ?? '';
        // El robo de home no es carrera impulsada
        $pending = $plays->filter(fn ($play) => $play['scored'] && ! $play['stole_home']);
        $balanced = $pending->count() === $plays->sum('rbi');
        $unbatted = $plays->where('scored', true)->count() - $plays->sum('rbi');

        $result = [];
        foreach ($plays as $index => $play) {
            if ($play['rbi'] === 0) {
                continue;
            }
            // En el jonrón el bateador anota con su propia impulsada
            $homer = $play['result'] === 'HR';
            $expected = $play['rbi'] - ($homer ? 1 : 0);
            $onBase = $pending->filter(fn ($runner, $i) => $i < $index);
            $scorers = null;
            if ($onBase->count() === $expected || ($balanced && $onBase->count() > $expected)) {
                $scored = $onBase->take($expected);
                $scorers = $scored->map($name)->values()->all();
                $pending = $pending->except($scored->keys()->all());
            }
            if ($homer) {
                $pending = $pending->except([$index]);
            }
            $result[] = [
                'batter' => $names[$play['row']] ?? '',
                'result' => $play['result'],
                'notation' => $play['notation'],
                'rbi' => $play['rbi'],
                'scorers' => $scorers,
            ];
        }

        // Las que quedan sin asignar son las que entraron sin impulsada, si cuadran
        $left = $pending->concat($plays->filter(fn ($play) => $play['scored'] && $play['stole_home']));

        return ['plays' => $result, 'unbatted' => [
            'runs' => max($unbatted, 0),
            'names' => $unbatted > 0 && $left->count() === $unbatted ? $left->map($name)->values()->all() : [],
        ]];
    }

    private function playerName(?Player $player, ?string $placeholder): string
    {
        return $player
            ? trim(implode(' ', array_filter([$player->first_name, $player->last_name, $player->second_last_name])))
            : (string) $placeholder;
    }

    /**
     * Turnos del orden al bat: cada uno es el titular seguido de sus cambios.
     *
     * @return array<int, array<int, array>>
     */
    private function slots(Collection $lines): array
    {
        $slots = [];
        $lines = $lines->sortBy([['batting_order', 'asc'], ['is_substitute', 'asc'], ['id', 'asc']])->values();
        foreach ($lines as $index => $line) {
            $row = $index + 1;
            $entry = [
                'row' => $row,
                'line' => $line,
                'sub' => $line->is_substitute && $slots !== [],
                'entered' => (int) $line->entered_inning,
                'plays' => $line->plateAppearances->sortBy([['inning', 'asc'], ['sequence', 'asc']])->values()
                    ->map(fn (GamePlateAppearance $play, int $i) => [
                        'key' => "{$row}:{$i}",
                        'row' => $row,
                        'inning' => (int) $play->inning,
                        'result' => $play->result,
                        'bases' => (int) $play->bases,
                        'out_on_base' => (bool) $play->out_on_base,
                        'out_during' => (int) $play->out_during_order,
                        'dp_runner' => (int) $play->dp_runner_order,
                        'runner' => (int) $play->runner_order,
                        'notation' => $play->notation,
                        'rbi' => (int) $play->rbi,
                        'scored' => (bool) $play->scored,
                        'stole_home' => in_array(4, GamePlateAppearance::parseSteals($play->stolen_bases), true),
                    ])->all(),
            ];
            if ($entry['sub']) {
                $slots[count($slots) - 1][] = $entry;
            } else {
                $slots[] = [$entry];
            }
        }

        return $slots;
    }

    /**
     * Quién batea en un turno en cierta entrada: el último cambio que ya entró, o el titular. El corredor
     * emergente batea hasta la siguiente vez que le toque al turno, no en el que corrió.
     */
    private function batterFor(array $slot, int $inning, array $used): array
    {
        $batter = $slot[0];
        foreach ($slot as $entry) {
            if (! $entry['sub'] || $entry['entered'] === 0 || $entry['entered'] > $inning) {
                continue;
            }
            if ($entry['entered'] === $inning) {
                $ranFor = collect($batter['plays'])->first(fn ($play) => $play['inning'] === $inning && $play['runner'] === $entry['row']);
                if ($ranFor && ! isset($used[$ranFor['key']])) {
                    continue;
                }
            }
            $batter = $entry;
        }

        return $batter;
    }

    /**
     * Recorre las jugadas en el orden al bat: con tres outs pasa a la siguiente entrada con el bateador que sigue.
     * Devuelve el próximo turno (entrada, outs y posición en el orden) y la última entrada con jugadas.
     *
     * @return array{inning: int, outs: int, slot: int, used: array<string, true>, turns: array<int, array>, last: int}
     */
    private function sequence(array $slots): array
    {
        $plays = collect($slots)->flatten(1)->flatMap(fn ($entry) => $entry['plays'])->keyBy('key');
        $used = $countedOuts = $dpOuts = $implicitDuring = [];
        $turns = [];
        $slot = 0;
        $inning = 1;
        $outs = 0;

        while (count($used) < $plays->count()) {
            $entry = $this->batterFor($slots[$slot], $inning, $used);
            $play = $this->nextPlay($entry, $inning, $used);

            if (! $play) {
                // La entrada se cerró sin 3 outs: sigue la primera entrada posterior con jugadas
                $later = $plays->filter(fn ($p) => ! isset($used[$p['key']]) && $p['inning'] > $inning)->min('inning');
                if ($later === null) {
                    break;
                }
                $inning = $later;
                $outs = 0;
                if (! $this->nextPlay($this->batterFor($slots[$slot], $inning, $used), $inning, $used)) {
                    foreach ($slots as $index => $candidate) {
                        if ($this->nextPlay($this->batterFor($candidate, $inning, $used), $inning, $used)) {
                            $slot = $index;
                            break;
                        }
                    }
                }

                continue;
            }

            $used[$play['key']] = true;
            $turns[] = $play;

            // Out en base sin indicar en qué turno fue: se cuenta en la bola ocupada (FC) de un bateador que sigue
            if ($play['out_on_base'] && ! $play['out_during']) {
                $during = $this->upcomingFieldersChoice($slots, $slot, $inning, $used, $plays, $implicitDuring);
                if ($during) {
                    $implicitDuring[$play['key']] = $during;
                }
            }

            // Doble play: el corredor indicado es el otro out, si seguía en base
            if ($play['result'] === 'DP' && $play['dp_runner']) {
                $runner = collect($turns)->slice(0, -1)->last(fn ($turn) => $turn['inning'] === $inning && $turn['row'] === $play['dp_runner']);
                if ($runner && $runner['bases'] >= 1 && $runner['bases'] <= 3 && ! $runner['out_on_base'] && ! isset($dpOuts[$runner['key']])) {
                    $dpOuts[$runner['key']] = true;
                    $outs++;
                }
            }

            $outs += GamePlateAppearance::OUTS[$play['result']] ?? 0;

            // Corredores puestos out en las bases durante este turno
            foreach ($plays as $runner) {
                if (! $runner['out_on_base'] || $runner['inning'] !== $inning || ! isset($used[$runner['key']]) || isset($countedOuts[$runner['key']])) {
                    continue;
                }
                $during = $runner['out_during'] ?: ($implicitDuring[$runner['key']] ?? null);
                if ($during === $play['row'] || (! $during && $runner['key'] === $play['key'])) {
                    $countedOuts[$runner['key']] = true;
                    $outs++;
                }
            }

            $slot = ($slot + 1) % count($slots);
            if ($outs >= 3) {
                $inning++;
                $outs = 0;
            }
        }

        return ['inning' => $inning, 'outs' => $outs, 'slot' => $slot, 'used' => $used, 'turns' => $turns, 'last' => (int) $plays->max('inning')];
    }

    private function nextPlay(array $entry, int $inning, array $used): ?array
    {
        foreach ($entry['plays'] as $play) {
            if ($play['inning'] === $inning && ! isset($used[$play['key']])) {
                return $play;
            }
        }

        return null;
    }

    // Renglón del bateador que sigue en la entrada (sin huecos) y bateó FC sin corredor out indicado
    private function upcomingFieldersChoice(array $slots, int $slot, int $inning, array $used, Collection $plays, array $implicitDuring): ?int
    {
        $count = count($slots);
        for ($k = 1; $k < $count; $k++) {
            $candidate = $this->batterFor($slots[($slot + $k) % $count], $inning, $used);
            $next = $this->nextPlay($candidate, $inning, $used);
            if (! $next) {
                return null;
            }
            if ($next['result'] !== 'FC') {
                continue;
            }
            $marked = $plays->contains(fn ($p) => $p['out_on_base'] && $p['inning'] === $inning
                && ($p['out_during'] === $candidate['row'] || ($implicitDuring[$p['key']] ?? null) === $candidate['row']));
            if (! $marked) {
                return $candidate['row'];
            }
        }

        return null;
    }

    /**
     * Renglones del lineup para mostrar. No incluye a la banca (cambios que aún no entran).
     */
    private function rows(array $slots, array $turns, array $averages): array
    {
        $runners = collect($slots)->flatten(1)->flatMap(fn ($entry) => $entry['plays'])->pluck('runner')->filter()->all();
        $rows = [];
        foreach ($slots as $index => $slot) {
            $entered = array_values(array_filter($slot, fn ($entry) => ! $entry['sub'] || $entry['entered'] > 0
                || $entry['plays'] || $entry['line']->pa > 0 || in_array($entry['row'], $runners, true)));
            foreach ($entered as $position => $entry) {
                /** @var GameBattingLine $line */
                $line = $entry['line'];
                $player = $line->player;
                $rows[] = [
                    'order' => $index + 1,
                    'is_substitute' => $entry['sub'],
                    'entered_inning' => $line->entered_inning,
                    // Ya salió: otro jugador ocupa su turno
                    'replaced' => $position < count($entered) - 1,
                    'player_id' => $line->player_id,
                    'name' => $this->playerName($player, $line->placeholder),
                    'photo_url' => $player?->photo_url,
                    'position' => $line->position,
                    'ab' => (int) $line->ab,
                    'r' => (int) $line->r,
                    'h' => (int) $line->h,
                    'doubles' => (int) $line->doubles,
                    'triples' => (int) $line->triples,
                    'hr' => (int) $line->hr,
                    'rbi' => (int) $line->rbi,
                    'bb' => (int) $line->bb,
                    'so' => (int) $line->so,
                    'sb' => (int) $line->sb,
                    'avg' => $averages[$line->player_id] ?? null,
                    'turn' => $turns[$entry['row']] ?? null,
                ];
            }
        }

        return $rows;
    }
}
