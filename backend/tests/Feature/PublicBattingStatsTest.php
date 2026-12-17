<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Estadísticas de bateo en el portal (/api/public/tournaments/{id}/stats/batting).
 */
class PublicBattingStatsTest extends TestCase
{
    use RefreshDatabase;

    private int $owner;

    private int $tournament;

    /** @var array{away: int, home: int} */
    private array $teams;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::create(['name' => 'Anotador', 'email' => 'anotador@example.com', 'password' => 'x'])->id;
        $this->tournament = $this->tournament();
        $team = fn ($name) => DB::table('teams')->insertGetId(['user_id' => $this->owner, 'name' => $name, 'short_name' => $name, 'abbreviation' => $name]);
        $this->teams = ['away' => $team('VEN'), 'home' => $team('TOM')];
        foreach ($this->teams as $teamId) {
            DB::table('tournament_team')->insert(['tournament_id' => $this->tournament, 'team_id' => $teamId]);
        }
    }

    private function tournament(array $values = []): int
    {
        return DB::table('tournaments')->insertGetId($values + ['user_id' => $this->owner, 'name' => 'Liga', 'is_public' => 1, 'is_active' => 1]);
    }

    private function player(string $first, string $last): int
    {
        return DB::table('players')->insertGetId(['user_id' => $this->owner, 'first_name' => $first, 'last_name' => $last]);
    }

    /**
     * Partido (visitante 2 - local 5, terminado salvo otro estado) con el bateo de los jugadores: [player_id, lado, columnas].
     */
    private function game(string $date, array $lines, string $status = 'final'): void
    {
        $number = DB::table('games')->count() + 1;
        $game = DB::table('games')->insertGetId([
            'tournament_id' => $this->tournament, 'round' => 1, 'matchday' => $number, 'series' => $number, 'series_game' => 1, 'game_number' => $number,
            'home_team_id' => $this->teams['home'], 'away_team_id' => $this->teams['away'],
            'scheduled_at' => "{$date} 19:00:00", 'status' => $status, 'home_score' => 5, 'away_score' => 2,
        ]);
        foreach ($lines as $order => [$player, $side, $stats]) {
            DB::table('game_batting_lines')->insert($stats + [
                'game_id' => $game, 'team_id' => $this->teams[$side], 'player_id' => $player, 'batting_order' => $order + 1,
            ]);
        }
    }

    public function test_bateo_a_la_fecha_con_los_que_califican(): void
    {
        $jose = $this->player('José', 'Pérez');
        $luis = $this->player('Luis', 'Ibarra');
        $this->game('2026-12-08', [
            [$jose, 'home', ['position' => 'SS', 'pa' => 4, 'ab' => 4, 'h' => 2, 'doubles' => 1, 'hr' => 1, 'rbi' => 3]],
            [$luis, 'away', ['position' => 'C', 'pa' => 1, 'ab' => 1, 'h' => 1]],
        ]);
        $this->game('2026-12-15', [[$jose, 'home', ['pa' => 4, 'ab' => 3, 'h' => 1, 'bb' => 1, 'hr' => 1]]]);

        $data = $this->getJson("/api/public/tournaments/{$this->tournament}/stats/batting?date=2026-12-15")->assertOk()->json();

        $this->assertSame(['id' => $this->tournament, 'name' => 'Liga'], $data['tournament']);
        $this->assertSame(['2026-12-15', 2], [$data['date'], $data['games']]);
        $players = collect($data['players'])->keyBy('name');
        $this->assertSame([2, 7, 3, 2, 3, 'SS', 'TOM'], [
            $players['José Pérez']['g'], $players['José Pérez']['ab'], $players['José Pérez']['h'],
            $players['José Pérez']['hr'], $players['José Pérez']['rbi'], $players['José Pérez']['position'],
            $players['José Pérez']['team']['abbreviation'],
        ]);
        $this->assertEqualsWithDelta(0.429, $players['José Pérez']['avg'], 0.0001);
        // 8 apariciones en 2 partidos de su equipo califican (2.3 por partido); 1 en 2 no
        $this->assertTrue($players['José Pérez']['qualified']);
        $this->assertFalse($players['Luis Ibarra']['qualified']);
        $this->assertArrayHasKey('photo_url', $players['Luis Ibarra']);

        // Antes del segundo partido sólo cuenta el primero
        $before = $this->getJson("/api/public/tournaments/{$this->tournament}/stats/batting?date=2026-12-10")->json();
        $this->assertSame([1, 1], [$before['games'], collect($before['players'])->firstWhere('name', 'José Pérez')['hr']]);
    }

    public function test_el_partido_en_juego_no_sube_los_turnos_para_calificar(): void
    {
        $veterano = $this->player('Carlos', 'Mora');
        $nuevo = $this->player('Alonso', 'Morales');
        $this->game('2026-12-14', [[$veterano, 'home', ['pa' => 3, 'ab' => 3, 'h' => 1]]]);
        // En juego: sus turnos cuentan, pero el equipo lleva sólo 1 partido terminado (2.3 apariciones)
        $this->game('2026-12-16', [
            [$veterano, 'home', ['pa' => 2, 'ab' => 2, 'h' => 1]],
            [$nuevo, 'home', ['pa' => 4, 'ab' => 4, 'h' => 2]],
        ], 'in_progress');

        $players = collect($this->getJson("/api/public/tournaments/{$this->tournament}/stats/batting?date=2026-12-16")->json('players'))->keyBy('name');

        $this->assertTrue($players['Alonso Morales']['qualified']);
        $this->assertTrue($players['Carlos Mora']['qualified']);
    }

    public function test_torneo_sin_bateo_capturado(): void
    {
        $data = $this->getJson("/api/public/tournaments/{$this->tournament}/stats/batting")->assertOk()->json();

        $this->assertSame([0, []], [$data['games'], $data['players']]);
    }

    public function test_solo_torneos_publicos_y_activos(): void
    {
        $private = $this->tournament(['name' => 'Privado', 'is_public' => 0]);
        $inactive = $this->tournament(['name' => 'Inactivo', 'is_active' => 0]);

        $this->getJson("/api/public/tournaments/{$private}/stats/batting")->assertNotFound();
        $this->getJson("/api/public/tournaments/{$inactive}/stats/batting")->assertNotFound();
        $this->getJson("/api/public/tournaments/{$this->tournament}/stats/batting?date=15-12-2026")->assertUnprocessable();
    }
}
