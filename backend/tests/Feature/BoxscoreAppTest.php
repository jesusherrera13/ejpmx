<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * API de la app de escritorio The Perfect Boxscore (/api/boxscore/*).
 */
class BoxscoreAppTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT = ['X-Client' => 'the-perfect-boxscore'];

    private function user(string $name = 'Anotador', string $email = 'anotador@example.com'): User
    {
        return User::create(['name' => $name, 'email' => $email, 'password' => Hash::make('secreto123')]);
    }

    private function login(string $email = 'anotador@example.com'): string
    {
        return $this->postJson('/api/boxscore/login',
            ['usuario' => $email, 'password' => 'secreto123'], self::CLIENT)
            ->assertOk()->json('token');
    }

    private function auth(string $token): array
    {
        return self::CLIENT + ['Authorization' => "Bearer $token"];
    }

    /** Torneo con un partido jugado: roster, lineup (titular, sustituto y provisional) y jugadas. */
    private function seedGame(int $ownerId): int
    {
        $tid = DB::table('tournaments')->insertGetId(['user_id' => $ownerId, 'name' => 'Liga Invernal']);
        $team = fn ($name, $abbr) => DB::table('teams')->insertGetId(
            ['user_id' => $ownerId, 'name' => $name, 'short_name' => $name, 'abbreviation' => $abbr]);
        $away = $team('Venados', 'VEN');
        $home = $team('Tomateros', 'TOM');
        $ttAway = DB::table('tournament_team')->insertGetId(['tournament_id' => $tid, 'team_id' => $away]);
        $ttHome = DB::table('tournament_team')->insertGetId(['tournament_id' => $tid, 'team_id' => $home]);
        $pos2b = DB::table('fielding_positions')->where('code', '2B')->value('id')
            ?? DB::table('fielding_positions')->insertGetId(['code' => '2B', 'name' => 'Segunda base', 'name_en' => 'Second baseman']);
        $player = fn ($first, $last) => DB::table('players')->insertGetId(
            ['user_id' => $ownerId, 'first_name' => $first, 'last_name' => $last]);
        $herrera = $player('Jesús', 'Herrera');
        $franco = $player('Luis', 'Franco');
        $mora = $player('Yobi', 'Mora');
        foreach ([[$ttAway, $herrera, $pos2b], [$ttAway, $franco, null], [$ttHome, $mora, null]] as [$tt, $p, $pos]) {
            DB::table('tournament_roster_players')->insert(
                ['tournament_team_id' => $tt, 'tournament_id' => $tid, 'player_id' => $p, 'fielding_position_id' => $pos]);
        }
        $game = DB::table('games')->insertGetId([
            'tournament_id' => $tid, 'round' => 1, 'matchday' => 1, 'series' => 1, 'series_game' => 1,
            'game_number' => 1, 'home_team_id' => $home, 'away_team_id' => $away,
            'scheduled_at' => '2026-11-05 19:00:00', 'home_score' => 2, 'away_score' => 3, 'away_errors' => 1,
            'boxscore_mode' => 'scorecard',
        ]);
        $line = fn (array $data) => DB::table('game_batting_lines')->insertGetId(
            ['game_id' => $game, 'team_id' => $away] + $data);
        $line(['player_id' => $franco, 'batting_order' => 2, 'position' => 'SS', 'ab' => 4, 'h' => 1, 'so' => 2]);
        $line(['player_id' => null, 'placeholder' => 'Emergente', 'batting_order' => 2, 'is_substitute' => 1,
               'entered_inning' => 7, 'ab' => 1]);
        $first = $line(['player_id' => $herrera, 'batting_order' => 1, 'position' => '2B',
                        'pa' => 4, 'ab' => 3, 'h' => 2, 'r' => 1, 'bb' => 1]);
        DB::table('game_plate_appearances')->insert(
            ['game_batting_line_id' => $first, 'inning' => 1, 'sequence' => 1, 'result' => '1B',
             'notation' => '9', 'bases' => 4, 'scored' => 1]);

        return $game;
    }

    public function test_rechaza_clientes_que_no_son_boxscore(): void
    {
        $this->user();
        $this->postJson('/api/boxscore/login', ['usuario' => 'anotador@example.com', 'password' => 'secreto123'])
            ->assertStatus(403);
    }

    public function test_login_por_correo_o_nombre(): void
    {
        $this->user();
        foreach (['anotador@example.com', 'Anotador'] as $usuario) {
            $this->postJson('/api/boxscore/login', ['usuario' => $usuario, 'password' => 'secreto123'], self::CLIENT)
                ->assertOk()
                ->assertJsonPath('user.name', 'Anotador')
                ->assertJsonStructure(['token', 'expires_at', 'user' => ['id', 'name', 'email']]);
        }
        $this->postJson('/api/boxscore/login', ['usuario' => 'Anotador', 'password' => 'otra'], self::CLIENT)
            ->assertStatus(401);
    }

    public function test_token_sin_habilidad_boxscore_o_sin_token(): void
    {
        $limited = $this->user()->createToken('otra', ['team'])->plainTextToken;
        $this->getJson('/api/boxscore/tournaments', $this->auth($limited))->assertStatus(403);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/boxscore/tournaments', self::CLIENT)->assertStatus(401);
    }

    public function test_torneos_partidos_rosters_y_partido(): void
    {
        $owner = $this->user();
        $token = $this->login();
        $game = $this->seedGame($owner->id);
        DB::table('tournaments')->insert(['user_id' => $owner->id, 'name' => 'Inactivo', 'is_active' => 0]);
        $tid = DB::table('games')->where('id', $game)->value('tournament_id');

        $this->getJson('/api/boxscore/me', $this->auth($token))->assertJsonPath('user.name', 'Anotador');

        $this->getJson('/api/boxscore/tournaments', $this->auth($token))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Liga Invernal');

        $this->getJson("/api/boxscore/tournaments/$tid/games", $this->auth($token))
            ->assertOk()
            ->assertJsonPath('data.0.away_team.name', 'Venados')
            ->assertJsonPath('data.0.home_team.name', 'Tomateros')
            ->assertJsonPath('data.0.status_name', 'Final')
            ->assertJsonPath('data.0.game_number', 1)
            ->assertJsonPath('data.0.game_date', '2026-11-05 19:00');

        $this->getJson("/api/boxscore/tournaments/$tid/rosters", $this->auth($token))
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Venados')                    // orden de inscripción
            ->assertJsonPath('data.0.players.0.name', 'Jesús Herrera')
            ->assertJsonPath('data.0.players.0.position', '2B');

        $this->getJson("/api/boxscore/games/$game", $this->auth($token))
            ->assertOk()
            ->assertJsonPath('data.away.team.name', 'Venados')
            ->assertJsonPath('data.away_errors', 1)
            ->assertJsonCount(2, 'data.away.roster')
            ->assertJsonPath('data.away.batting.0.name', 'Jesús Herrera')  // ordenado por turno
            ->assertJsonPath('data.away.batting.0.h', 2)
            ->assertJsonPath('data.away.batting.0.plays.0.result', '1B')
            ->assertJsonPath('data.away.batting.0.plays.0.scored', true)
            ->assertJsonPath('data.away.batting.1.k', 2)                   // so -> k
            ->assertJsonPath('data.away.batting.2.name', 'Emergente')      // sin jugador: provisional
            ->assertJsonPath('data.away.batting.2.sub_order', 1)
            ->assertJsonPath('data.away.batting.2.entered_inning', 7)
            ->assertJsonCount(0, 'data.home.batting')
            ->assertJsonPath('data.home.roster.0.name', 'Yobi Mora');
    }

    public function test_no_ve_lo_de_otro_usuario_salvo_administrador(): void
    {
        $this->user();
        $otro = $this->user('Otro', 'otro@example.com');
        $game = $this->seedGame($otro->id);
        $tid = DB::table('games')->where('id', $game)->value('tournament_id');

        $token = $this->login();
        $this->getJson('/api/boxscore/tournaments', $this->auth($token))->assertJsonCount(0, 'data');
        $this->getJson("/api/boxscore/tournaments/$tid/games", $this->auth($token))->assertStatus(404);
        $this->getJson("/api/boxscore/games/$game", $this->auth($token))->assertStatus(404);
        $this->app['auth']->forgetGuards();

        $admin = $this->user('Admin', 'admin@example.com');
        $admin->assignRole(Role::firstOrCreate(['name' => 'Administrador', 'guard_name' => 'web']));
        $adminToken = $this->login('admin@example.com');
        $this->getJson('/api/boxscore/tournaments', $this->auth($adminToken))->assertJsonCount(1, 'data');
        $this->getJson("/api/boxscore/games/$game", $this->auth($adminToken))->assertOk();
    }

    /** Scorecard como lo manda la app: titular + cambio en el turno 1, provisional en el 2. */
    private function scorecardPayload(int $game, array $override = []): array
    {
        $g = DB::table('games')->find($game);
        $herrera = DB::table('players')->where('first_name', 'Jesús')->value('id');
        $franco = DB::table('players')->where('first_name', 'Luis')->value('id');

        return array_replace([
            'innings' => 9,
            'away_score' => 0, 'home_score' => 0, 'away_hits' => 0, 'home_hits' => 0,
            'away_errors' => 1, 'home_errors' => 0, 'away_lob' => 0, 'home_lob' => 0,
            'batting' => [
                ['team_id' => $g->away_team_id, 'player_id' => $herrera, 'position' => '2B', 'is_substitute' => false,
                 'plate_appearances' => [
                     ['inning' => 1, 'result' => '1B', 'notation' => '9', 'bases' => 1, 'scored' => false,
                      'stolen_bases' => [2], 'runner_order' => 2, 'runner_base' => 1],
                     ['inning' => 3, 'result' => 'KS'],
                 ]],
                ['team_id' => $g->away_team_id, 'player_id' => $franco, 'position' => 'PR', 'is_substitute' => true,
                 'entered_inning' => 1, 'plate_appearances' => []],
                ['team_id' => $g->away_team_id, 'player_id' => null, 'placeholder' => 'Bateador 2', 'is_substitute' => false,
                 'plate_appearances' => [['inning' => 1, 'result' => 'HR', 'rbi' => 2, 'bases' => 4, 'scored' => true]]],
            ],
        ], $override);
    }

    public function test_termina_antes_de_las_9_entradas_y_se_reanuda(): void
    {
        $owner = $this->user();
        $token = $this->login();
        $game = $this->seedGame($owner->id);
        // Aún hoy y empatado o no, sin marcarlo seguiría "En juego"
        DB::table('games')->where('id', $game)->update(['scheduled_at' => now()->startOfDay()]);
        $status = fn () => DB::table('games')->where('id', $game)->value('status');

        // Sin "finished" (versiones anteriores de la app) el estado no cambia
        $this->putJson("/api/boxscore/games/$game", $this->scorecardPayload($game), $this->auth($token))
            ->assertOk()->assertJsonPath('data.finished', false)->assertJsonPath('data.innings', 9);
        $this->assertSame('scheduled', $status());

        $this->putJson("/api/boxscore/games/$game",
            $this->scorecardPayload($game, ['innings' => 7, 'finished' => true]), $this->auth($token))
            ->assertOk()
            ->assertJsonPath('data.finished', true)
            ->assertJsonPath('data.innings', 7)
            ->assertJsonPath('data.status_name', 'Final')
            ->assertJsonCount(7, 'data.line_score.home');
        $this->assertSame('final', $status());

        // Corregir algo ya terminado, sin mandar "finished", lo deja en Final
        $this->putJson("/api/boxscore/games/$game", $this->scorecardPayload($game, ['innings' => 7]), $this->auth($token))->assertOk();
        $this->assertSame('final', $status());

        $this->putJson("/api/boxscore/games/$game", $this->scorecardPayload($game, ['finished' => false]), $this->auth($token))
            ->assertOk()->assertJsonPath('data.finished', false)->assertJsonPath('data.innings', 9);
        $this->assertSame('scheduled', $status());

        // Reanudar solo quita el Final: los demás estados del organizador se respetan
        DB::table('games')->where('id', $game)->update(['status' => 'suspended']);
        $this->putJson("/api/boxscore/games/$game", $this->scorecardPayload($game, ['finished' => false]), $this->auth($token))->assertOk();
        $this->assertSame('suspended', $status());

        $this->putJson("/api/boxscore/games/$game", $this->scorecardPayload($game, ['finished' => 'quizá']), $this->auth($token))
            ->assertStatus(422);
    }

    public function test_guarda_y_quita_extra_innings(): void
    {
        $owner = $this->user();
        $token = $this->login();
        $game = $this->seedGame($owner->id);
        $payload = $this->scorecardPayload($game, ['innings' => 10]);
        $payload['batting'][0]['plate_appearances'][] = ['inning' => 10, 'result' => 'HR', 'rbi' => 1, 'bases' => 4, 'scored' => true];

        $this->putJson("/api/boxscore/games/$game", $payload, $this->auth($token))
            ->assertOk()
            ->assertJsonPath('data.innings', 10)
            ->assertJsonPath('data.line_score.away.9', 1)
            ->assertJsonPath('data.line_score.home.9', null);
        $runs = DB::table('games')->where('id', $game)->value('away_score');

        // Quitar la entrada borra sus jugadas y carreras
        $this->putJson("/api/boxscore/games/$game", $this->scorecardPayload($game), $this->auth($token))
            ->assertOk()->assertJsonPath('data.innings', 9)->assertJsonPath('data.away_runs', $runs - 1);
        $this->assertSame(0, DB::table('game_plate_appearances')->where('inning', 10)->count());
    }

    /**
     * La web se actualiza sola (cada 10 s) comparando el box score del servidor con el último que conoce; tras guardar,
     * lo que responde el PUT tiene que ser idéntico a volver a consultarlo para no recargar lo propio.
     */
    public function test_la_respuesta_de_guardar_es_igual_a_volver_a_consultar(): void
    {
        $owner = $this->user();
        $game = $this->seedGame($owner->id);
        $tid = DB::table('games')->where('id', $game)->value('tournament_id');
        Sanctum::actingAs($owner);

        $saved = $this->putJson("/api/tournaments/$tid/games/$game/boxscore",
            ['mode' => 'scorecard'] + $this->scorecardPayload($game))->assertOk()->json();

        $this->assertSame($saved, $this->getJson("/api/tournaments/$tid/games/$game/boxscore")->assertOk()->json());
    }

    public function test_sube_y_quita_la_foto_del_jugador(): void
    {
        Storage::fake('public');
        $owner = $this->user();
        $token = $this->login();
        $game = $this->seedGame($owner->id);
        $herrera = DB::table('players')->where('first_name', 'Jesús')->value('id');

        $url = $this->withHeaders($this->auth($token))
            ->post("/api/boxscore/players/$herrera/photo", ['photo' => UploadedFile::fake()->image('foto.jpg', 900, 1200)])
            ->assertOk()->json('photo_url');
        $path = DB::table('players')->where('id', $herrera)->value('photo');
        $this->assertSame("players/$herrera.webp", $path);   // una sola foto por jugador
        Storage::disk('public')->assertExists($path);
        $this->assertMatchesRegularExpression('#/storage/players/'.$herrera.'\.webp\?v=\d+$#', $url);

        // La captura web la recibe con los jugadores del partido
        $tid = DB::table('games')->where('id', $game)->value('tournament_id');
        Sanctum::actingAs($owner);
        $players = collect($this->getJson("/api/tournaments/$tid/games/$game/boxscore")->assertOk()->json('players'));
        $this->assertSame($url, $players->firstWhere('id', $herrera)['photo_url']);
        $this->app['auth']->forgetGuards();

        // Otra foto sobrescribe la anterior (mismo archivo) y "quitar" lo borra
        $this->withHeaders($this->auth($token))
            ->post("/api/boxscore/players/$herrera/photo", ['photo' => UploadedFile::fake()->image('otra.png', 400, 400)])
            ->assertOk();
        $this->assertSame(["players/$herrera.webp"], Storage::disk('public')->files('players'));
        $this->withHeaders($this->auth($token))->deleteJson("/api/boxscore/players/$herrera/photo")
            ->assertOk()->assertJsonPath('photo_url', null);
        $this->assertNull(DB::table('players')->where('id', $herrera)->value('photo'));
        $this->assertSame([], Storage::disk('public')->files('players'));
    }

    public function test_foto_de_tarjeta_aparte_de_la_de_perfil(): void
    {
        Storage::fake('public');
        $owner = $this->user();
        $token = $this->login();
        $game = $this->seedGame($owner->id);
        $herrera = DB::table('players')->where('first_name', 'Jesús')->value('id');
        $upload = fn (string $route, string $name) => $this->withHeaders($this->auth($token))
            ->post("/api/boxscore/players/$herrera/$route", ['photo' => UploadedFile::fake()->image($name, 900, 1200)])
            ->assertOk();

        $upload('photo', 'perfil.jpg');
        $url = $upload('card-photo', 'tarjeta.jpg')->json('card_photo_url');
        $upload('card-photo', 'otra.jpg');
        $this->assertMatchesRegularExpression('#/storage/players/'.$herrera.'-card\.webp\?v=\d+$#', $url);
        $files = Storage::disk('public')->files('players');
        sort($files);
        $this->assertSame(["players/$herrera-card.webp", "players/$herrera.webp"], $files);

        // La captura web recibe las dos
        $tid = DB::table('games')->where('id', $game)->value('tournament_id');
        Sanctum::actingAs($owner);
        $player = collect($this->getJson("/api/tournaments/$tid/games/$game/boxscore")->json('players'))
            ->firstWhere('id', $herrera);
        $this->assertStringContainsString("players/$herrera-card.webp", $player['card_photo_url']);
        $this->assertStringContainsString("players/$herrera.webp", $player['photo_url']);
        $this->app['auth']->forgetGuards();

        // Quitar la de tarjeta no toca la de perfil
        $this->withHeaders($this->auth($token))->deleteJson("/api/boxscore/players/$herrera/card-photo")
            ->assertOk()->assertJsonPath('card_photo_url', null);
        $this->assertSame(["players/$herrera.webp"], Storage::disk('public')->files('players'));
        $this->assertNotNull(DB::table('players')->where('id', $herrera)->value('photo'));
    }

    public function test_estadisticas_de_temporada(): void
    {
        $owner = $this->user();
        $token = $this->login();
        $game = $this->seedGame($owner->id);
        $tid = DB::table('games')->where('id', $game)->value('tournament_id');
        $herrera = DB::table('players')->where('first_name', 'Jesús')->value('id');
        DB::table('game_batting_lines')->where('player_id', $herrera)->update(['hr' => 1, 'rbi' => 2]);

        $rows = collect($this->getJson("/api/boxscore/tournaments/$tid/stats/batting", $this->auth($token))
            ->assertOk()->assertJsonPath('games', 1)->json('data'));
        $this->assertSame(
            ['player_id' => $herrera, 'team_id' => DB::table('games')->where('id', $game)->value('away_team_id'),
             'g' => 1, 'ab' => 3, 'h' => 2, 'hr' => 1, 'rbi' => 2, 'r' => 1, 'avg' => 0.667],
            $rows->firstWhere('player_id', $herrera));
        $this->app['auth']->forgetGuards();

        $this->user('Otro', 'otro@example.com');
        $this->getJson("/api/boxscore/tournaments/$tid/stats/batting", $this->auth($this->login('otro@example.com')))
            ->assertNotFound();
    }

    public function test_foto_rechaza_jugador_de_otro_usuario_y_archivo_que_no_es_imagen(): void
    {
        Storage::fake('public');
        $owner = $this->user();
        $this->seedGame($owner->id);
        $herrera = DB::table('players')->where('first_name', 'Jesús')->value('id');
        $this->user('Otro', 'otro@example.com');

        $other = $this->login('otro@example.com');
        $this->withHeaders($this->auth($other))
            ->post("/api/boxscore/players/$herrera/photo", ['photo' => UploadedFile::fake()->image('foto.jpg')])
            ->assertNotFound();
        $this->app['auth']->forgetGuards();

        $token = $this->login();
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->auth($token) + ['Accept' => 'application/json'])
            ->post("/api/boxscore/players/$herrera/photo", ['photo' => UploadedFile::fake()->create('virus.exe', 10)])
            ->assertStatus(422);
    }

    public function test_guarda_el_scorecard_de_la_app_y_lo_devuelve_por_turno(): void
    {
        $owner = $this->user();
        $token = $this->login();
        $game = $this->seedGame($owner->id);

        $this->putJson("/api/boxscore/games/$game", $this->scorecardPayload($game), $this->auth($token))
            ->assertOk()
            // Renglón 2 es el cambio del turno 1; el provisional es el turno 2
            ->assertJsonPath('data.away.batting.0.name', 'Jesús Herrera')
            ->assertJsonPath('data.away.batting.1.name', 'Luis Franco')
            ->assertJsonPath('data.away.batting.1.batting_order', 1)
            ->assertJsonPath('data.away.batting.1.sub_order', 1)
            ->assertJsonPath('data.away.batting.1.row', 2)
            ->assertJsonPath('data.away.batting.2.name', 'Bateador 2')
            ->assertJsonPath('data.away.batting.2.batting_order', 2)
            ->assertJsonPath('data.away.batting.0.plays.0.runner_order', 2)
            ->assertJsonPath('data.away.batting.0.plays.0.stolen_bases', '2')
            ->assertJsonPath('data.away.batting.0.plays.1.result', 'KS')
            // R y H salen de los turnos, como en la web
            ->assertJsonPath('data.away_runs', 1)          // el HR; el corredor emergente sigue en 1ra
            ->assertJsonPath('data.away_errors', 1);

        $this->assertSame('scorecard', DB::table('games')->where('id', $game)->value('boxscore_mode'));
        $this->assertSame(0, DB::table('game_batting_lines')->where('game_id', $game)->where('player_id', null)
            ->where('placeholder', 'Emergente')->count()); // el lineup anterior se reemplazó
    }

    /** Varias jugadas del partido pueden robar la misma base; repetida en una misma jugada cuenta una vez. */
    public function test_varios_jugadores_roban_la_misma_base(): void
    {
        $owner = $this->user();
        $token = $this->login();
        $game = $this->seedGame($owner->id);
        $g = DB::table('games')->find($game);
        $single = fn (int $inning, array $steals) => ['inning' => $inning, 'result' => '1B', 'bases' => max($steals), 'stolen_bases' => $steals];

        $this->putJson("/api/boxscore/games/$game", $this->scorecardPayload($game, ['batting' => [
            ['team_id' => $g->away_team_id, 'placeholder' => 'Bateador 1', 'plate_appearances' => [$single(1, [2]), $single(3, [2, 3])]],
            ['team_id' => $g->away_team_id, 'placeholder' => 'Bateador 2', 'plate_appearances' => [$single(1, [2, 2])]],
            ['team_id' => $g->home_team_id, 'placeholder' => 'Bateador 1', 'plate_appearances' => [$single(1, [2])]],
        ]]), $this->auth($token))
            ->assertOk()
            ->assertJsonPath('data.away.batting.0.plays.0.stolen_bases', '2')
            ->assertJsonPath('data.away.batting.0.plays.1.stolen_bases', '2,3')
            ->assertJsonPath('data.away.batting.1.plays.0.stolen_bases', '2')
            ->assertJsonPath('data.home.batting.0.plays.0.stolen_bases', '2');
    }

    public function test_guarda_los_lanzadores_de_la_app_y_los_devuelve(): void
    {
        $owner = $this->user();
        $token = $this->login();
        $game = $this->seedGame($owner->id);
        $g = DB::table('games')->find($game);
        $mora = DB::table('players')->where('first_name', 'Yobi')->value('id');
        $stats = ['outs' => 3, 'h' => 1, 'singles' => 0, 'doubles' => 0, 'triples' => 0, 'hr' => 1, 'r' => 2,
            'so' => 1, 'bb' => 0, 'hbp' => 0];
        $payload = $this->scorecardPayload($game) + ['pitching' => [
            ['team_id' => $g->home_team_id, 'player_id' => $mora, 'placeholder' => null, 'entered_inning' => null,
             'entered_outs' => null, 'er' => 1, 'pitches' => 45, 'balks' => 0] + $stats,
            ['team_id' => $g->home_team_id, 'player_id' => null, 'placeholder' => 'Relevista 1', 'entered_inning' => 3,
             'entered_outs' => 2, 'er' => null, 'pitches' => 0, 'balks' => 1] + array_map(fn () => 0, $stats),
        ]];

        $this->putJson("/api/boxscore/games/$game", $payload, $this->auth($token))
            ->assertOk()
            ->assertJsonPath('data.home.pitching.0.name', 'Yobi Mora')
            ->assertJsonPath('data.home.pitching.0.er', 1)
            ->assertJsonPath('data.home.pitching.0.pitches', 45)
            ->assertJsonPath('data.home.pitching.1.name', 'Relevista 1')
            ->assertJsonPath('data.home.pitching.1.entered_inning', 3)
            ->assertJsonPath('data.home.pitching.1.entered_outs', 2)
            ->assertJsonPath('data.home.pitching.1.balks', 1)
            ->assertJsonPath('data.away.pitching', []);
        $this->assertSame(2, DB::table('game_pitching_lines')->where('game_id', $game)->count());
        $this->assertSame(3, DB::table('game_pitching_lines')->where('game_id', $game)->where('player_id', $mora)->value('outs'));

        // Sin "pitching" (versiones de la app sin lanzadores) se conservan los guardados
        $this->putJson("/api/boxscore/games/$game", $this->scorecardPayload($game), $this->auth($token))->assertOk();
        $this->assertSame(2, DB::table('game_pitching_lines')->where('game_id', $game)->count());
    }

    public function test_guardar_rechaza_jugador_repetido_y_de_otro_usuario(): void
    {
        $owner = $this->user();
        $token = $this->login();
        $game = $this->seedGame($owner->id);
        $payload = $this->scorecardPayload($game);
        $payload['batting'][2]['player_id'] = $payload['batting'][0]['player_id']; // Herrera dos veces
        $message = $this->putJson("/api/boxscore/games/$game", $payload, $this->auth($token))
            ->assertStatus(422)->json('message');
        $this->assertStringStartsWith('Un jugador aparece más de una vez en el lineup.', $message);

        $otro = $this->user('Otro', 'otro@example.com');
        $ajeno = $this->seedGame($otro->id);
        $this->putJson("/api/boxscore/games/$ajeno", $this->scorecardPayload($ajeno), $this->auth($token))
            ->assertStatus(404);
    }

    /** [id del torneo, id de Venados, id de Herrera, id de Franco] del torneo de seedGame. */
    private function rosterIds(int $game): array
    {
        $tid = DB::table('games')->where('id', $game)->value('tournament_id');
        $venados = DB::table('teams')->where('abbreviation', 'VEN')->where('user_id',
            DB::table('tournaments')->where('id', $tid)->value('user_id'))->value('id');
        $herrera = DB::table('players')->where('last_name', 'Herrera')->orderByDesc('id')->value('id');
        $franco = DB::table('players')->where('last_name', 'Franco')->orderByDesc('id')->value('id');

        return [$tid, $venados, $herrera, $franco];
    }

    public function test_roster_del_equipo_con_posiciones_y_temporada(): void
    {
        $owner = $this->user();
        $token = $this->login();
        [$tid, $venados] = $this->rosterIds($this->seedGame($owner->id));

        $this->getJson("/api/boxscore/tournaments/$tid/teams/$venados/roster", $this->auth($token))
            ->assertOk()
            ->assertJsonPath('team.name', 'Venados')
            ->assertJsonPath('season_started', true)       // ya tiene un partido
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Jesús Herrera')
            ->assertJsonPath('data.0.first_name', 'Jesús')
            ->assertJsonPath('data.0.position', '2B')
            ->assertJsonPath('data.1.position', null)
            ->assertJsonStructure(['positions' => [['id', 'code', 'name']]]);

        // Equipo que no está inscrito en el torneo
        $otro = DB::table('teams')->insertGetId(['user_id' => $owner->id, 'name' => 'Algodoneros', 'short_name' => 'Algodoneros', 'abbreviation' => 'ALG']);
        $this->getJson("/api/boxscore/tournaments/$tid/teams/$otro/roster", $this->auth($token))->assertStatus(404);
    }

    public function test_edita_al_jugador_del_roster(): void
    {
        $owner = $this->user();
        $token = $this->login();
        [$tid, $venados, $herrera] = $this->rosterIds($this->seedGame($owner->id));
        $ss = DB::table('fielding_positions')->insertGetId(['code' => 'SSX', 'name' => 'Parador', 'name_en' => 'Shortstop']);
        $url = "/api/boxscore/tournaments/$tid/teams/$venados/roster/$herrera";

        $this->putJson($url, [
            'first_name' => 'Jesús Manuel', 'second_last_name' => 'Quintero',
            'curp' => 'heqj900101hslrns09', 'birthdate' => '1990-01-01', 'fielding_position_id' => $ss,
        ], $this->auth($token))
            ->assertOk()
            ->assertJsonPath('data.name', 'Jesús Manuel Herrera Quintero')
            ->assertJsonPath('data.curp', 'HEQJ900101HSLRNS09')
            ->assertJsonPath('data.birthdate', '1990-01-01')
            ->assertJsonPath('data.position', 'SSX');
        $this->assertSame('Herrera', DB::table('players')->where('id', $herrera)->value('last_name'));

        // Sin posición; lo que no viene no cambia
        $this->putJson($url, ['fielding_position_id' => null], $this->auth($token))
            ->assertOk()->assertJsonPath('data.position', null)->assertJsonPath('data.curp', 'HEQJ900101HSLRNS09');

        $this->putJson($url, ['first_name' => '', 'curp' => 'corta'], $this->auth($token))
            ->assertStatus(422)->assertJsonValidationErrors(['first_name', 'curp']);
    }

    public function test_quitar_del_roster_es_baja_si_la_temporada_ya_empezo(): void
    {
        $owner = $this->user();
        $token = $this->login();
        $game = $this->seedGame($owner->id);
        [$tid, $venados, $herrera, $franco] = $this->rosterIds($game);
        $url = fn ($player) => "/api/boxscore/tournaments/$tid/teams/$venados/roster/$player";

        $this->deleteJson($url($herrera), [], $this->auth($token))
            ->assertOk()
            ->assertJsonPath('season_started', true)
            ->assertJsonPath('movement.movement', 'baja')
            ->assertJsonPath('movement.season_started', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Luis Franco');
        $this->assertDatabaseMissing('tournament_roster_players', ['tournament_id' => $tid, 'player_id' => $herrera]);
        $this->assertDatabaseHas('roster_movements', ['player_id' => $herrera, 'movement' => 'baja', 'season_started' => true]);

        // Ya no está en el roster
        $this->deleteJson($url($herrera), [], $this->auth($token))->assertStatus(404);

        // Sin partidos, quitarlo no es una baja de temporada
        DB::table('game_plate_appearances')->delete();
        DB::table('game_batting_lines')->delete();
        DB::table('games')->delete();
        $this->deleteJson($url($franco), [], $this->auth($token))
            ->assertOk()
            ->assertJsonPath('season_started', false)
            ->assertJsonPath('movement.season_started', false)
            ->assertJsonCount(0, 'data');
    }

    public function test_roster_de_otro_usuario_no_se_ve_ni_se_cambia(): void
    {
        $this->user();
        $token = $this->login();
        $otro = $this->user('Otro', 'otro@example.com');
        [$tid, $venados, $herrera] = $this->rosterIds($this->seedGame($otro->id));
        $url = "/api/boxscore/tournaments/$tid/teams/$venados/roster";

        $this->getJson($url, $this->auth($token))->assertStatus(404);
        $this->putJson("$url/$herrera", ['first_name' => 'X'], $this->auth($token))->assertStatus(404);
        $this->deleteJson("$url/$herrera", [], $this->auth($token))->assertStatus(404);
        $this->assertDatabaseHas('tournament_roster_players', ['player_id' => $herrera]);
    }

    public function test_logout_revoca_solo_el_token_de_la_app(): void
    {
        $user = $this->user();
        $token = $this->login();
        $user->createToken('auth_token');

        $this->postJson('/api/boxscore/logout', [], $this->auth($token))->assertOk();
        $this->assertSame(['auth_token'], $user->fresh()->tokens()->pluck('name')->all());
    }
}
