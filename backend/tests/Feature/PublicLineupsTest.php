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

    public function test_sin_turno_si_el_local_no_necesita_batear_la_ultima(): void
    {
        DB::table('games')->where('id', $this->game)->update(['home_score' => 1, 'line_score' => json_encode(['away' => [0], 'home' => [null]])]);
        $this->lineup('away', $this->outs(1));
        $this->lineup('home', array_fill(0, 9, []));
        $this->lineups()->assertJsonPath('games.0.lineups.live', null);
    }
}
