<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Historial de un jugador (/api/players/{player}/history): torneos y equipos donde ha participado.
 */
class PlayerHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private int $playerId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('dueno@example.com');
        $this->playerId = DB::table('players')->insertGetId(['user_id' => $this->owner->id, 'first_name' => 'Luis', 'last_name' => 'García']);
        Sanctum::actingAs($this->owner);
    }

    private function user(string $email): User
    {
        return User::create(['name' => $email, 'email' => $email, 'password' => Hash::make('secreto123')]);
    }

    private function tournament(string $name): int
    {
        return DB::table('tournaments')->insertGetId(['user_id' => $this->owner->id, 'name' => $name]);
    }

    private function team(string $name): int
    {
        return DB::table('teams')->insertGetId(['user_id' => $this->owner->id, 'name' => $name, 'short_name' => $name, 'abbreviation' => substr($name, 0, 3)]);
    }

    private function game(int $tournament, int $home, int $away, int $number = 1): int
    {
        return DB::table('games')->insertGetId([
            'tournament_id' => $tournament, 'round' => 1, 'matchday' => $number, 'series' => $number, 'series_game' => 1,
            'game_number' => $number, 'home_team_id' => $home, 'away_team_id' => $away, 'scheduled_at' => '2026-01-10 19:00:00',
        ]);
    }

    private function history()
    {
        return $this->getJson("/api/players/{$this->playerId}/history")->assertOk();
    }

    public function test_transferencia_muestra_ambos_equipos(): void
    {
        $tournament = $this->tournament('Chevezone');
        [$a, $b] = [$this->team('Jaguares'), $this->team('Tomateros')];
        $this->postJson("/api/tournaments/{$tournament}/teams", ['team_ids' => [$a, $b]])->assertCreated();
        $this->game($tournament, $a, $b);
        $this->postJson("/api/tournaments/{$tournament}/teams/{$a}/players", ['player_ids' => [$this->playerId]])->assertCreated();
        $this->postJson("/api/tournaments/{$tournament}/teams/{$a}/players/{$this->playerId}/transfer", ['to_team_id' => $b])->assertOk();

        $rows = collect($this->history()->assertJsonCount(2)->json())->keyBy('team');
        $this->assertTrue($rows['Tomateros']['is_current']);
        $this->assertNull($rows['Tomateros']['left_at']);
        $this->assertFalse($rows['Jaguares']['is_current']);
        $this->assertNotNull($rows['Jaguares']['joined_at']);
        $this->assertNotNull($rows['Jaguares']['left_at']);
        $this->assertSame('Chevezone', $rows['Jaguares']['tournament']);
    }

    public function test_cuenta_los_juegos_aunque_no_haya_bitacora(): void
    {
        $tournament = $this->tournament('Viejo');
        [$a, $b] = [$this->team('Jaguares'), $this->team('Tomateros')];
        [$first, $second] = [$this->game($tournament, $a, $b), $this->game($tournament, $b, $a, 2)];
        $line = ['team_id' => $a, 'player_id' => $this->playerId];
        DB::table('game_batting_lines')->insert(['game_id' => $first, 'batting_order' => 1] + $line);
        // Bateó y lanzó en el primero: es un solo juego
        DB::table('game_pitching_lines')->insert(['game_id' => $first, 'pitching_order' => 1] + $line);
        DB::table('game_pitching_lines')->insert(['game_id' => $second, 'pitching_order' => 1] + $line);

        $this->history()->assertJsonCount(1)
            ->assertJsonPath('0.team', 'Jaguares')
            ->assertJsonPath('0.games', 2)
            ->assertJsonPath('0.joined_at', null)
            ->assertJsonPath('0.is_current', false);
    }

    public function test_omite_a_quien_salio_antes_de_la_temporada_y_torneos_eliminados(): void
    {
        $tournament = $this->tournament('Chevezone');
        $team = $this->team('Jaguares');
        $url = "/api/tournaments/{$tournament}/teams/{$team}/players";
        $this->postJson("/api/tournaments/{$tournament}/teams", ['team_ids' => [$team]])->assertCreated();
        $this->postJson($url, ['player_ids' => [$this->playerId]])->assertCreated();
        $this->history()->assertJsonCount(1);

        $this->deleteJson("{$url}/{$this->playerId}")->assertOk();
        $this->history()->assertJsonCount(0);

        $this->postJson($url, ['player_ids' => [$this->playerId]])->assertCreated();
        DB::table('tournaments')->where('id', $tournament)->update(['deleted_at' => now()]);
        $this->history()->assertJsonCount(0);
    }

    public function test_solo_lo_ve_el_propietario(): void
    {
        Sanctum::actingAs($this->user('otro@example.com'));
        $this->getJson("/api/players/{$this->playerId}/history")->assertNotFound();
    }
}
