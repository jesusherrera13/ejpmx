<?php

namespace Tests\Feature;

use App\Models\RosterMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Bitácora de altas y bajas (/api/tournaments/{tournament}/movements): se registran al inscribir o retirar
 * equipos y al agregar o quitar jugadores del roster; con la temporada iniciada, quitar es una baja.
 */
class RosterMovementTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private int $tournamentId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::create(['name' => 'Dueño', 'email' => 'dueno@example.com', 'password' => Hash::make('secreto123')]);
        $this->tournamentId = DB::table('tournaments')->insertGetId(['user_id' => $this->owner->id, 'name' => 'Chevezone 2026']);
        Sanctum::actingAs($this->owner);
    }

    private function team(string $name, string $abbr): int
    {
        return DB::table('teams')->insertGetId(['user_id' => $this->owner->id, 'name' => $name, 'short_name' => $name, 'abbreviation' => $abbr]);
    }

    private function player(string $first, string $last): int
    {
        return DB::table('players')->insertGetId(['user_id' => $this->owner->id, 'first_name' => $first, 'last_name' => $last]);
    }

    private function playersUrl(int $teamId, string $suffix = ''): string
    {
        return "/api/tournaments/{$this->tournamentId}/teams/{$teamId}/players{$suffix}";
    }

    private function addGame(int $home, int $away): void
    {
        DB::table('games')->insert([
            'tournament_id' => $this->tournamentId, 'round' => 1, 'matchday' => 1, 'series' => 1, 'series_game' => 1,
            'game_number' => 1, 'home_team_id' => $home, 'away_team_id' => $away, 'scheduled_at' => '2026-12-01 19:00:00',
        ]);
    }

    public function test_alta_y_baja_de_jugador_antes_y_despues_de_iniciar_la_temporada(): void
    {
        $fog = $this->team('Familia Osuna Gaytán', 'FOG');
        $jm = $this->team('Jaguares', 'JM');
        $this->postJson("/api/tournaments/{$this->tournamentId}/teams", ['team_ids' => [$fog, $jm]])->assertCreated();
        $carlos = $this->player('Carlos Adrián', 'Flores');

        // Antes del primer partido: alta y baja quedan registradas, pero sin temporada iniciada
        $this->postJson($this->playersUrl($fog), ['player_ids' => [$carlos]])
            ->assertCreated()->assertJsonPath('season_started', false);
        $this->deleteJson($this->playersUrl($fog, "/{$carlos}"))
            ->assertOk()->assertJsonPath('movement.movement', 'baja')->assertJsonPath('movement.season_started', false);

        // Con un partido la temporada ya empezó: quitarlo es una baja formal con fecha y hora
        $this->addGame($fog, $jm);
        $this->postJson($this->playersUrl($fog), ['player_ids' => [$carlos]])
            ->assertCreated()->assertJsonPath('season_started', true);
        $baja = $this->deleteJson($this->playersUrl($fog, "/{$carlos}"))->assertOk()
            ->assertJsonPath('season_started', true)
            ->assertJsonPath('movement.player_id', $carlos)
            ->assertJsonPath('movement.team_id', $fog)
            ->assertJsonPath('movement.season_started', true)
            ->assertJsonPath('movement.user_id', $this->owner->id)
            ->json('movement');
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $baja['occurred_at']);

        // Queda libre para darse de alta en otro equipo del torneo
        $this->getJson($this->playersUrl($jm))->assertOk()->assertJsonPath('available.0.id', $carlos);
        $this->postJson($this->playersUrl($jm), ['player_ids' => [$carlos]])->assertCreated();

        // Bitácora del jugador, de la más reciente a la más antigua
        $movements = $this->getJson("/api/tournaments/{$this->tournamentId}/movements?player_id={$carlos}")
            ->assertOk()->assertJsonCount(5)->json();
        $this->assertSame(
            [['alta', $jm, true], ['baja', $fog, true], ['alta', $fog, true], ['baja', $fog, false], ['alta', $fog, false]],
            array_map(fn ($m) => [$m['movement'], $m['team_id'], $m['season_started']], $movements)
        );
        $this->assertSame('Carlos Adrián', $movements[0]['player']['first_name']);
        $this->assertSame('Jaguares', $movements[0]['team']['name']);

        $this->getJson("/api/tournaments/{$this->tournamentId}/movements?movement=baja&subject=player")
            ->assertOk()->assertJsonCount(2);
    }

    public function test_quitar_a_quien_no_esta_en_el_roster_no_registra_nada(): void
    {
        $fog = $this->team('Familia Osuna Gaytán', 'FOG');
        $this->postJson("/api/tournaments/{$this->tournamentId}/teams", ['team_ids' => [$fog]])->assertCreated();

        $this->deleteJson($this->playersUrl($fog, '/'.$this->player('Nadie', 'Fuera')))->assertNotFound();
        $this->assertSame(0, RosterMovement::whereNotNull('player_id')->count());
    }

    public function test_transferir_da_de_baja_en_un_equipo_y_de_alta_en_el_otro(): void
    {
        $fog = $this->team('Familia Osuna Gaytán', 'FOG');
        $jm = $this->team('Jaguares', 'JM');
        $this->postJson("/api/tournaments/{$this->tournamentId}/teams", ['team_ids' => [$fog, $jm]])->assertCreated();
        $this->addGame($fog, $jm);
        $jesus = $this->player('Jesús', 'Herrera');
        $this->postJson($this->playersUrl($fog), ['player_ids' => [$jesus]])->assertCreated();
        $position = DB::table('fielding_positions')->value('id')
            ?? DB::table('fielding_positions')->insertGetId(['code' => 'P', 'name' => 'Lanzador', 'name_en' => 'Pitcher']);
        $this->putJson($this->playersUrl($fog, "/{$jesus}"), ['fielding_position_id' => $position])->assertOk();

        $this->postJson($this->playersUrl($fog, "/{$jesus}/transfer"), ['to_team_id' => $jm])->assertOk()
            ->assertJsonCount(0, 'roster')
            ->assertJsonCount(0, 'available')
            ->assertJsonPath('movement.movement', 'baja')
            ->assertJsonPath('movement.team_id', $fog)
            ->assertJsonPath('to_team.id', $jm)
            ->assertJsonPath('to_team.roster_count', 1);

        // Queda en el roster del nuevo equipo con su misma posición
        $this->getJson($this->playersUrl($jm))->assertOk()
            ->assertJsonCount(1, 'roster')
            ->assertJsonPath('roster.0.id', $jesus)
            ->assertJsonPath('roster.0.fielding_position_id', $position);

        $movements = $this->getJson("/api/tournaments/{$this->tournamentId}/movements?player_id={$jesus}")->assertOk()->json();
        $this->assertSame(
            [['alta', $jm, 'transferencia'], ['baja', $fog, 'transferencia'], ['alta', $fog, 'manual']],
            array_map(fn ($m) => [$m['movement'], $m['team_id'], $m['source']], $movements)
        );
    }

    public function test_transferencia_invalida_no_cambia_nada(): void
    {
        $fog = $this->team('Familia Osuna Gaytán', 'FOG');
        $jm = $this->team('Jaguares', 'JM');
        $fuera = $this->team('No inscrito', 'NOI');
        $this->postJson("/api/tournaments/{$this->tournamentId}/teams", ['team_ids' => [$fog, $jm]])->assertCreated();
        $jesus = $this->player('Jesús', 'Herrera');
        $this->postJson($this->playersUrl($fog), ['player_ids' => [$jesus]])->assertCreated();
        $url = $this->playersUrl($fog, "/{$jesus}/transfer");

        $this->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('to_team_id');
        $this->postJson($url, ['to_team_id' => $fog])->assertUnprocessable()->assertJsonValidationErrors('to_team_id');
        $this->postJson($url, ['to_team_id' => $fuera])->assertUnprocessable()->assertJsonValidationErrors('to_team_id');
        // No está en el roster de origen
        $this->postJson($this->playersUrl($jm, "/{$jesus}/transfer"), ['to_team_id' => $fog])->assertNotFound();
        // Eliminado del catálogo: solo se puede dar de baja
        DB::table('players')->where('id', $jesus)->update(['deleted_at' => now()]);
        $this->postJson($url, ['to_team_id' => $jm])->assertUnprocessable();

        Sanctum::actingAs(User::create(['name' => 'Otro', 'email' => 'otro@example.com', 'password' => Hash::make('secreto123')]));
        $this->postJson($url, ['to_team_id' => $jm])->assertNotFound();

        $this->assertSame(1, RosterMovement::where('player_id', $jesus)->count());
        $this->assertSame(1, DB::table('tournament_roster_players')->where('player_id', $jesus)->count());
    }

    public function test_retirar_un_equipo_registra_su_baja_y_la_de_su_roster(): void
    {
        $fog = $this->team('Familia Osuna Gaytán', 'FOG');
        $jm = $this->team('Jaguares', 'JM');
        $this->putJson("/api/tournaments/{$this->tournamentId}/teams", ['team_ids' => [$fog, $jm]])->assertOk();
        $a = $this->player('Carlos', 'Acuña');
        $b = $this->player('David', 'Tirado');
        $this->postJson($this->playersUrl($fog), ['player_ids' => [$a, $b]])->assertCreated();

        $this->putJson("/api/tournaments/{$this->tournamentId}/teams", ['team_ids' => [$jm]])->assertOk();

        $teamMoves = $this->getJson("/api/tournaments/{$this->tournamentId}/movements?subject=team&team_id={$fog}")->assertOk()->json();
        $this->assertSame(['baja', 'alta'], array_column($teamMoves, 'movement'));

        $playerBajas = RosterMovement::where('team_id', $fog)->where('movement', 'baja')->whereNotNull('player_id')->get();
        $this->assertEqualsCanonicalizing([$a, $b], $playerBajas->pluck('player_id')->all());
        $this->assertSame(['equipo'], $playerBajas->pluck('source')->unique()->values()->all());

        // DELETE del equipo restante también deja su baja
        $this->deleteJson("/api/tournaments/{$this->tournamentId}/teams/{$jm}")->assertOk();
        $this->assertSame(1, RosterMovement::where('team_id', $jm)->whereNull('player_id')->where('movement', 'baja')->count());
    }

    public function test_la_bitacora_es_solo_del_propietario(): void
    {
        $otro = User::create(['name' => 'Otro', 'email' => 'otro@example.com', 'password' => Hash::make('secreto123')]);
        Sanctum::actingAs($otro);

        $this->getJson("/api/tournaments/{$this->tournamentId}/movements")->assertNotFound();
    }
}
