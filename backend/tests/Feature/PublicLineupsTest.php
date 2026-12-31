<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Lineups y turno al bat de los partidos en el portal (/api/public/tournaments/{id}/games?lineups=1).
 */
class PublicLineupsTest extends TestCase
{
    use RefreshDatabase;

    private int $tournament;

    private int $game;

    /** @var array{away: int, home: int} */
    private array $teams;

    protected function setUp(): void
    {
        parent::setUp();
        $owner = User::create(['name' => 'Anotador', 'email' => 'anotador@example.com', 'password' => 'x'])->id;
        $this->tournament = DB::table('tournaments')->insertGetId(['user_id' => $owner, 'name' => 'Liga', 'is_public' => 1, 'is_active' => 1]);
        $team = fn ($name) => DB::table('teams')->insertGetId(['user_id' => $owner, 'name' => $name, 'short_name' => $name, 'abbreviation' => $name]);
        $this->teams = ['away' => $team('VEN'), 'home' => $team('TOM')];
        $this->game = DB::table('games')->insertGetId([
            'tournament_id' => $this->tournament, 'round' => 1, 'matchday' => 1, 'series' => 1, 'series_game' => 1, 'game_number' => 1,
            'home_team_id' => $this->teams['home'], 'away_team_id' => $this->teams['away'],
            'scheduled_at' => '2026-12-15 19:00:00', 'status' => 'in_progress', 'boxscore_mode' => 'scorecard',
            'home_score' => 0, 'away_score' => 0, 'line_score' => json_encode(['away' => array_fill(0, 9, null), 'home' => array_fill(0, 9, null)]),
        ]);
    }

    /**
     * Lineup de un equipo: cada renglón con sus jugadas [entrada, resultado, otros campos].
     */
    private function lineup(string $side, array $rows): void
    {
        foreach ($rows as $index => $row) {
            $line = DB::table('game_batting_lines')->insertGetId(($row['line'] ?? []) + [
                'game_id' => $this->game, 'team_id' => $this->teams[$side],
                'placeholder' => strtoupper($side[0]).($index + 1), 'batting_order' => $index + 1,
            ]);
            foreach ($row['plays'] ?? [] as $n => $play) {
                DB::table('game_plate_appearances')->insert(($play[2] ?? []) + [
                    'game_batting_line_id' => $line, 'inning' => $play[0], 'sequence' => $n + 1, 'result' => $play[1],
                ]);
            }
        }
    }

    private function outs(int $inning, int $batters = 3, int $size = 9): array
    {
        return array_map(fn ($i) => $i < $batters ? ['plays' => [[$inning, 'GO']]] : [], range(0, $size - 1));
    }

    private function lineups(): TestResponse
    {
        return $this->getJson("/api/public/tournaments/{$this->tournament}/games?date=2026-12-15&lineups=1")->assertOk();
    }

    private function assertTurns(string $side, array $names, array $live): void
    {
        $data = $this->lineups()->json('games.0.lineups');
        $this->assertSame($live, $data['live'] ? [$data['live']['half'], $data['live']['inning'], $data['live']['outs']] : null);
        $turns = collect($data[$side])->whereNotNull('turn')->pluck('name', 'turn');
        $this->assertSame($names, [$turns['at_bat'] ?? null, $turns['on_deck'] ?? null, $turns['in_hole'] ?? null]);
        $this->assertCount(0, collect($data[$side === 'away' ? 'home' : 'away'])->whereNotNull('turn'));
    }

    public function test_sin_el_parametro_no_manda_lineups(): void
    {
        $this->lineup('away', $this->outs(1));
        $this->getJson("/api/public/tournaments/{$this->tournament}/games?date=2026-12-15")
            ->assertOk()->assertJsonMissingPath('games.0.lineups');
    }

    public function test_ventana_sin_dias_anteriores_no_los_repite(): void
    {
        $base = collect((array) DB::table('games')->find($this->game))->except('id')->all();
        foreach (['2026-12-08', '2026-12-10', '2026-12-20'] as $i => $day) {
            DB::table('games')->insert(['scheduled_at' => "{$day} 19:00:00", 'game_number' => $i + 2] + $base);
        }
        $dates = fn (int $before) => array_column($this->getJson(
            "/api/public/tournaments/{$this->tournament}/games?around=2026-12-15&before={$before}&after=2"
        )->assertOk()->json('games'), 'date');

        $this->assertSame(['2026-12-15', '2026-12-20'], $dates(0));
        $this->assertSame(['2026-12-10', '2026-12-15', '2026-12-20'], $dates(1));
    }

    public function test_al_empezar_batea_el_primero_del_visitante(): void
    {
        $this->lineup('away', array_fill(0, 9, []));
        $this->lineup('home', array_fill(0, 9, []));
        $this->assertTurns('away', ['A1', 'A2', 'A3'], ['top', 1, 0]);
    }

    public function test_con_tres_outs_batea_el_local_y_luego_sigue_el_orden_del_visitante(): void
    {
        $this->lineup('away', $this->outs(1));
        $this->lineup('home', [['plays' => [[1, 'KS']]], ...array_fill(0, 8, [])]);
        $this->assertTurns('home', ['H2', 'H3', 'H4'], ['bottom', 1, 1]);

        foreach (DB::table('game_batting_lines')->where('team_id', $this->teams['home'])->whereIn('batting_order', [2, 3])->pluck('id') as $id) {
            DB::table('game_plate_appearances')->insert(['game_batting_line_id' => $id, 'inning' => 1, 'result' => 'GO']);
        }
        $this->assertTurns('away', ['A4', 'A5', 'A6'], ['top', 2, 0]);
    }

    public function test_el_orden_al_bat_da_la_vuelta(): void
    {
        $this->lineup('away', [...array_fill(0, 7, ['plays' => [[1, 'BB', ['bases' => 4, 'scored' => 1]]]]), [], []]);
        $this->lineup('home', array_fill(0, 9, []));
        $this->assertTurns('away', ['A8', 'A9', 'A1'], ['top', 1, 0]);
    }

    public function test_doble_play_cuenta_al_corredor(): void
    {
        $this->lineup('away', [
            ['plays' => [[1, '1B', ['bases' => 1]]]],
            ['plays' => [[1, 'DP', ['dp_runner_order' => 1]]]],
            [], [],
        ]);
        $this->assertTurns('away', ['A3', 'A4', 'A1'], ['top', 1, 2]);
    }

    public function test_out_en_base_cuenta_en_la_bola_ocupada(): void
    {
        // Dos outs y corredor: el out en base sin turno indicado es el 3er out, en el FC y no antes
        $this->lineup('away', [
            ['plays' => [[1, 'GO']]],
            ['plays' => [[1, 'GO']]],
            ['plays' => [[1, '1B', ['bases' => 1, 'out_on_base' => 1]]]],
            ['plays' => [[1, 'FC', ['bases' => 1]]]],
            [], [],
        ]);
        $this->lineup('home', $this->outs(1));
        $this->assertTurns('away', ['A5', 'A6', 'A1'], ['top', 2, 0]);
    }

    public function test_el_cambio_ocupa_el_turno_y_la_banca_no_sale(): void
    {
        $this->lineup('away', [
            [],
            ['line' => ['is_substitute' => 1, 'entered_inning' => 1, 'position' => 'PH']],
            ['line' => ['is_substitute' => 1, 'placeholder' => 'Banca']],
            [], [],
        ]);
        $this->lineup('home', array_fill(0, 9, []));
        $this->assertTurns('away', ['A2', 'A4', 'A5'], ['top', 1, 0]);

        $away = $this->lineups()->json('games.0.lineups.away');
        $this->assertSame(['A1', 'A2', 'A4', 'A5'], array_column($away, 'name'));
        $this->assertSame([true, false, false, false], array_column($away, 'replaced'));
        $this->assertSame([1, 1, 2, 3], array_column($away, 'order'));
    }

    public function test_entrada_cerrada_a_mano_sin_tres_outs(): void
    {
        $this->lineup('away', $this->outs(1, 2));
        $this->lineup('home', [['plays' => [[1, 'GO']]], ...array_fill(0, 8, [])]);
        $this->assertTurns('home', ['H2', 'H3', 'H4'], ['bottom', 1, 1]);
    }

    public function test_sin_turno_si_termino_o_no_se_captura_por_turnos(): void
    {
        $this->lineup('away', array_fill(0, 9, []));
        $this->lineup('home', array_fill(0, 9, []));
        foreach ([['status' => 'final'], ['status' => 'in_progress', 'boxscore_mode' => 'batting']] as $change) {
            DB::table('games')->where('id', $this->game)->update($change);
            $response = $this->lineups()->assertJsonPath('games.0.lineups.live', null)->assertJsonCount(9, 'games.0.lineups.away');
            $this->assertCount(0, collect($response->json('games.0.lineups.away'))->whereNotNull('turn'));
        }
    }

    private function player(string $name): int
    {
        return DB::table('players')->insertGetId([
            'user_id' => DB::table('users')->value('id'), 'first_name' => $name, 'last_name' => 'Pérez',
        ]);
    }

    public function test_avg_de_la_temporada_hasta_el_dia_del_partido(): void
    {
        [$ana, $beto] = [$this->player('Ana'), $this->player('Beto')];
        $this->lineup('away', [
            ['line' => ['player_id' => $ana, 'placeholder' => null, 'ab' => 2, 'h' => 0]],
            ['line' => ['player_id' => $beto, 'placeholder' => null]],
            [],
        ]);
        $base = collect((array) DB::table('games')->find($this->game))->except('id')->all();
        $other = DB::table('tournaments')->insertGetId(['user_id' => DB::table('users')->value('id'), 'name' => 'Otra']);
        // Cuenta el partido anterior; no el posterior ni el de otro torneo
        foreach ([['2026-12-08 19:00:00', $this->tournament, 1], ['2026-12-20 19:00:00', $this->tournament, 4], ['2026-12-08 19:00:00', $other, 4]] as $i => [$at, $tournament, $hits]) {
            $game = DB::table('games')->insertGetId(['scheduled_at' => $at, 'tournament_id' => $tournament, 'game_number' => $i + 2] + $base);
            DB::table('game_batting_lines')->insert(['game_id' => $game, 'team_id' => $this->teams['away'], 'player_id' => $ana, 'batting_order' => 1, 'ab' => 4, 'h' => $hits]);
        }

        // Turnos de un compañero en otro partido: solo cuentan para el equipo
        DB::table('game_batting_lines')->insert(['game_id' => $this->game + 1, 'team_id' => $this->teams['away'], 'placeholder' => 'Otro', 'batting_order' => 2, 'ab' => 2, 'h' => 2]);

        $lineups = $this->lineups()->json('games.0.lineups');
        $this->assertSame([0.167, null, null], array_column($lineups['away'], 'avg'));
        $this->assertSame(['away' => 0.375, 'home' => null], $lineups['team_avg']);
    }

    public function test_lanzador_al_que_enfrentan(): void
    {
        $this->lineup('away', [['plays' => [[1, 'GO']]], ...array_fill(0, 8, [])]);
        $this->lineup('home', [['line' => ['position' => 'P']], ...array_fill(0, 8, [])]);
        $pitcher = fn () => $this->lineups()->json('games.0.lineups.live.pitcher.name');
        $add = fn (string $side, int $order, array $line) => DB::table('game_pitching_lines')->insert($line + [
            'game_id' => $this->game, 'team_id' => $this->teams[$side], 'pitching_order' => $order,
        ]);

        // Sin lanzadores capturados: el P del lineup
        $this->assertSame('H1', $pitcher());

        $add('away', 1, ['placeholder' => 'Del que batea']);
        $add('home', 1, ['player_id' => $this->player('Abridor')]);
        $add('home', 2, ['placeholder' => 'Relevista', 'entered_inning' => 1, 'entered_outs' => 2]);
        $this->assertSame('Abridor Pérez', $pitcher());

        // Con el segundo out ya entró el relevista
        $second = DB::table('game_batting_lines')->where('team_id', $this->teams['away'])->where('batting_order', 2)->value('id');
        DB::table('game_plate_appearances')->insert(['game_batting_line_id' => $second, 'inning' => 1, 'result' => 'GO']);
        $this->assertSame('Relevista', $pitcher());
    }

    public function test_sin_lanzador_capturado_es_null(): void
    {
        $this->lineup('away', array_fill(0, 9, []));
        $this->lineup('home', array_fill(0, 9, []));
        $this->lineups()->assertJsonPath('games.0.lineups.live.inning', 1)->assertJsonPath('games.0.lineups.live.pitcher', null);
    }

    public function test_sin_turno_si_el_local_no_necesita_batear_la_ultima(): void
    {
        DB::table('games')->where('id', $this->game)->update(['home_score' => 1, 'line_score' => json_encode(['away' => [0], 'home' => [null]])]);
        $this->lineup('away', $this->outs(1));
        $this->lineup('home', array_fill(0, 9, []));
        $this->lineups()->assertJsonPath('games.0.lineups.live', null);
    }

    public function test_jugadas_de_anotacion_con_quien_impulso_y_quien_anoto(): void
    {
        $scored = ['bases' => 4, 'scored' => 1];
        $this->lineup('away', [
            ['plays' => [[1, 'BB', $scored]]],
            ['plays' => [[1, '1B', $scored]]],
            ['plays' => [[1, '2B', ['rbi' => 1, 'notation' => 'F8'] + $scored]]],
            ['plays' => [[1, 'HR', ['rbi' => 3] + $scored]]],
            [],
        ]);
        $this->lineup('home', array_fill(0, 5, []));

        $scoring = $this->lineups()->json('games.0.lineups.scoring');
        $this->assertCount(1, $scoring);
        $this->assertSame([1, 'top', 4, 0], [$scoring[0]['inning'], $scoring[0]['half'], $scoring[0]['away'], $scoring[0]['home']]);
        $this->assertSame([
            ['batter' => 'A3', 'result' => '2B', 'notation' => 'F8', 'rbi' => 1, 'scorers' => ['A1']],
            ['batter' => 'A4', 'result' => 'HR', 'notation' => null, 'rbi' => 3, 'scorers' => ['A2', 'A3']],
        ], $scoring[0]['plays']);
        $this->assertSame(['runs' => 0, 'names' => []], $scoring[0]['unbatted']);
    }

    public function test_robo_de_home_y_corredor_emergente_en_las_jugadas_de_anotacion(): void
    {
        $this->lineup('away', [
            ['plays' => [[1, '3B', ['bases' => 4, 'scored' => 1, 'stolen_bases' => '4']]]],
            ['plays' => [[1, '1B', ['bases' => 4, 'scored' => 1, 'runner_order' => 3, 'runner_base' => 1]]]],
            ['line' => ['is_substitute' => 1, 'entered_inning' => 1, 'position' => 'PR']],
            ['plays' => [[1, '2B', ['bases' => 2, 'rbi' => 1]]]],
            [],
        ]);

        $half = $this->lineups()->json('games.0.lineups.scoring.0');
        $this->assertSame(['A3'], $half['plays'][0]['scorers']);
        $this->assertSame(['runs' => 1, 'names' => ['A1']], $half['unbatted']);
    }

    public function test_no_adivina_quien_anoto_si_hubo_carreras_sin_impulsada(): void
    {
        // Anotaron A1 y A2 con una sola impulsada: no se sabe cuál entró con el hit de A3
        $this->lineup('away', [
            ['plays' => [[1, 'BB', ['bases' => 4, 'scored' => 1]]]],
            ['plays' => [[1, 'BB', ['bases' => 4, 'scored' => 1]]]],
            ['plays' => [[1, '1B', ['bases' => 1, 'rbi' => 1]]]],
            [],
        ]);

        $half = $this->lineups()->json('games.0.lineups.scoring.0');
        $this->assertNull($half['plays'][0]['scorers']);
        $this->assertSame(['runs' => 1, 'names' => []], $half['unbatted']);
        $this->assertSame(2, $half['away']);
    }

    public function test_sin_carreras_no_hay_jugadas_y_los_lanzadores_traen_su_linea(): void
    {
        $this->lineup('away', $this->outs(1));
        foreach ([['Abridor', 1, 7, 4], ['Sin entrar', 2, 0, 0]] as [$name, $order, $outs, $so]) {
            DB::table('game_pitching_lines')->insert(['game_id' => $this->game, 'team_id' => $this->teams['home'],
                'placeholder' => $name, 'pitching_order' => $order, 'outs' => $outs, 'so' => $so]);
        }
        $this->lineups()->assertJsonPath('games.0.lineups.scoring', [])
            ->assertJsonPath('games.0.lineups.pitching.away', [])
            ->assertJsonPath('games.0.lineups.pitching.home', [['name' => 'Abridor', 'outs' => 7, 'h' => 0, 'r' => 0, 'bb' => 0, 'so' => 4]]);
    }
}
