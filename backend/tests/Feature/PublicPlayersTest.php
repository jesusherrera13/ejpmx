<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Listado y perfil de jugadores en el portal (/api/public/players).
 */
class PublicPlayersTest extends TestCase
{
    use RefreshDatabase;

    private int $owner;

    private array $teams = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::create(['name' => 'Anotador', 'email' => 'anotador@example.com', 'password' => 'x'])->id;
        foreach (['VEN', 'TOM', 'AGU'] as $name) {
            $this->teams[$name] = DB::table('teams')->insertGetId(['user_id' => $this->owner, 'name' => $name, 'short_name' => $name, 'abbreviation' => $name]);
        }
    }

    private function tournament(string $name, array $values = []): int
    {
        return DB::table('tournaments')->insertGetId($values + ['user_id' => $this->owner, 'name' => $name, 'is_public' => 1, 'is_active' => 1]);
    }

    private function player(string $first, array $values = []): int
    {
        return DB::table('players')->insertGetId($values + [
            'user_id' => $this->owner, 'first_name' => $first, 'last_name' => 'Pérez', 'is_active' => 1,
            'curp' => sprintf('XEXX010101HNEXXX%02d', DB::table('players')->count()), 'birthdate' => '2001-01-01',
        ]);
    }

    private function roster(int $tournament, string $team, int $player, string $at): void
    {
        $enrolled = DB::table('tournament_team')->insertGetId(['tournament_id' => $tournament, 'team_id' => $this->teams[$team]]);
        DB::table('tournament_roster_players')->insert(['tournament_team_id' => $enrolled, 'tournament_id' => $tournament, 'player_id' => $player, 'created_at' => $at]);
    }

    /** Partido que el visitante pierde 2-5 contra TOM */
    private function game(int $tournament, string $date, string $away): int
    {
        $number = DB::table('games')->count() + 1;

        return DB::table('games')->insertGetId([
            'tournament_id' => $tournament, 'round' => 1, 'matchday' => $number, 'series' => $number, 'series_game' => 1, 'game_number' => $number,
            'home_team_id' => $this->teams['TOM'], 'away_team_id' => $this->teams[$away],
            'scheduled_at' => "{$date} 19:00:00", 'status' => 'final', 'home_score' => 5, 'away_score' => 2,
        ]);
    }

    private function bat(int $game, string $team, int $player, array $stats): void
    {
        DB::table('game_batting_lines')->insert($stats + ['game_id' => $game, 'team_id' => $this->teams[$team], 'player_id' => $player, 'batting_order' => 1]);
    }

    public function test_listado_con_los_activos_y_sin_datos_personales(): void
    {
        $liga = $this->tournament('Liga');
        $ana = $this->player('Ana');
        $this->player('Beto');
        $this->player('Inactivo', ['is_active' => 0]);
        $this->player('Borrado', ['deleted_at' => '2026-01-01 00:00:00']);
        $this->roster($liga, 'VEN', $ana, '2026-01-01 00:00:00');
        $this->bat($this->game($liga, '2026-12-01', 'VEN'), 'VEN', $ana, ['ab' => 4, 'h' => 1, 'hr' => 1, 'rbi' => 2]);

        $response = $this->getJson('/api/public/players')->assertOk()->assertJsonCount(2)
            ->assertJsonPath('0.name', 'Ana Pérez')->assertJsonPath('0.team.name', 'VEN')
            ->assertJsonPath('0.g', 1)->assertJsonPath('0.avg', 0.25)->assertJsonPath('0.hr', 1)->assertJsonPath('0.rbi', 2)
            ->assertJsonPath('1.name', 'Beto Pérez')->assertJsonPath('1.team', null)->assertJsonPath('1.g', 0)->assertJsonPath('1.avg', null);
        $this->assertStringNotContainsString('XEXX', $response->getContent());
        $this->assertStringNotContainsString('birthdate', $response->getContent());
    }

    public function test_carrera_por_temporada_y_equipo(): void
    {
        $ana = $this->player('Ana');
        $primera = $this->tournament('Primera');
        $segunda = $this->tournament('Segunda');
        $this->bat($this->game($segunda, '2026-12-01', 'VEN'), 'VEN', $ana, ['ab' => 4, 'h' => 2, 'doubles' => 1]);
        $this->bat($this->game($primera, '2025-12-01', 'VEN'), 'VEN', $ana, ['ab' => 3, 'h' => 0]);
        $this->bat($this->game($primera, '2025-12-08', 'AGU'), 'AGU', $ana, ['ab' => 1, 'h' => 1, 'hr' => 1]);
        // Torneos que no se ven en el portal: no cuentan
        foreach ([['is_public' => 0], ['is_active' => 0], ['deleted_at' => '2026-01-01 00:00:00']] as $i => $hidden) {
            $this->bat($this->game($this->tournament("Oculto {$i}", $hidden), '2026-12-02', 'VEN'), 'VEN', $ana, ['ab' => 9, 'h' => 9]);
        }

        $data = $this->getJson("/api/public/players/{$ana}")->assertOk()->json();
        $this->assertStringNotContainsString('XEXX', json_encode($data));
        $this->assertSame(['Primera', 'Segunda'], array_column(array_column($data['batting']['seasons'], 'tournament'), 'name'));
        $first = $data['batting']['seasons'][0];
        $this->assertSame(['VEN', 'AGU'], array_column(array_column($first['teams'], 'team'), 'name'));
        $this->assertSame([2, 4, 1, 0.25], [$first['total']['g'], $first['total']['ab'], $first['total']['h'], $first['total']['avg']]);
        $career = $data['batting']['career'];
        $this->assertSame([3, 8, 3, 0.375, 0.875], [$career['g'], $career['ab'], $career['h'], $career['avg'], $career['slg']]);
        $this->assertNull($data['pitching']);
        $this->assertSame(['2026-12-01', '2025-12-08', '2025-12-01'], array_column($data['last_games'], 'date'));
        $this->assertSame([false, 'TOM'], [$data['last_games'][0]['is_home'], $data['last_games'][0]['opponent']]);
    }

    public function test_pitcheo_de_carrera(): void
    {
        $ana = $this->player('Ana');
        $game = $this->game($this->tournament('Liga'), '2026-12-01', 'VEN');
        DB::table('game_pitching_lines')->insert(['game_id' => $game, 'team_id' => $this->teams['TOM'], 'player_id' => $ana,
            'pitching_order' => 1, 'outs' => 18, 'h' => 4, 'r' => 2, 'er' => 1, 'bb' => 2, 'so' => 7]);

        $data = $this->getJson("/api/public/players/{$ana}")->assertOk()->assertJsonPath('batting', null)->json();
        $career = $data['pitching']['career'];
        $this->assertSame([1, 1, 1, 18, 7], [$career['g'], $career['gs'], $career['w'], $career['outs'], $career['so']]);
        $this->assertEquals([1.5, 1.0], [$career['era'], $career['whip']]);
        $this->assertTrue($data['last_games'][0]['is_home']);
    }

    public function test_perfil_sin_partidos_o_no_disponible(): void
    {
        $this->getJson('/api/public/players/'.$this->player('Ana'))->assertOk()
            ->assertJsonPath('batting', null)->assertJsonPath('pitching', null)->assertJsonPath('last_games', []);
        $this->getJson('/api/public/players/'.$this->player('Inactivo', ['is_active' => 0]))->assertNotFound();
        $this->getJson('/api/public/players/999')->assertNotFound();
    }
}
