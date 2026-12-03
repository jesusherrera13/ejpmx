<?php

namespace Tests\Feature;

use App\Models\Player;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Foto de perfil del jugador desde el modal Editar Jugador (/api/players/{player}/photo): una sola por
 * jugador (players/{id}.webp) y limpieza de las sobrantes (players:cleanup-photos).
 */
class PlayerPhotoTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email): User
    {
        return User::create(['name' => $email, 'email' => $email, 'password' => Hash::make('secreto123')]);
    }

    private function player(User $owner, string $first = 'Christian'): Player
    {
        return Player::create(['user_id' => $owner->id, 'first_name' => $first, 'last_name' => 'Monroy']);
    }

    private function upload(Player $player, string $name = 'perfil.jpg')
    {
        return $this->post("/api/players/{$player->id}/photo",
            ['photo' => UploadedFile::fake()->image($name, 1000, 800)], ['Accept' => 'application/json']);
    }

    public function test_una_sola_foto_por_jugador_que_se_sobrescribe_y_se_quita(): void
    {
        Storage::fake('public');
        $owner = $this->user('dueno@example.com');
        $player = $this->player($owner);
        Sanctum::actingAs($owner);

        $url = $this->upload($player)->assertOk()
            ->assertJsonPath('id', $player->id)->assertJsonPath('user.id', $owner->id)->json('photo_url');
        $this->assertSame("players/{$player->id}.webp", $player->fresh()->photo);
        $this->assertMatchesRegularExpression('#/storage/players/'.$player->id.'\.webp\?v=\d+$#', $url);

        // El listado de jugadores trae la foto para abrir el modal con ella
        $this->getJson('/api/players')->assertOk()->assertJsonPath('0.photo_url', $url);

        // Cambiarla varias veces no deja archivos de más
        $this->upload($player, 'otra.png')->assertOk();
        $this->upload($player, 'tercera.webp')->assertOk();
        $this->assertSame(["players/{$player->id}.webp"], Storage::disk('public')->files('players'));

        $this->deleteJson("/api/players/{$player->id}/photo")->assertOk()->assertJsonPath('photo_url', null);
        $this->assertNull($player->fresh()->photo);
        $this->assertSame([], Storage::disk('public')->files('players'));
    }

    public function test_la_url_cambia_de_version_al_cambiar_la_foto(): void
    {
        Storage::fake('public');
        $owner = $this->user('dueno@example.com');
        $player = $this->player($owner);
        Sanctum::actingAs($owner);

        $first = $this->upload($player)->json('photo_url');
        // Mismo archivo, versión distinta (fecha de modificación): el navegador no reusa la anterior
        touch(Storage::disk('public')->path("players/{$player->id}.webp"), time() - 60);
        $older = $player->fresh()->photo_url;
        $second = $this->upload($player, 'otra.png')->json('photo_url');
        $this->assertNotSame($older, $second);
        $this->assertSame(strtok($first, '?'), strtok($second, '?'));
    }

    public function test_reemplazar_una_foto_con_nombre_viejo_la_borra(): void
    {
        Storage::fake('public');
        $owner = $this->user('dueno@example.com');
        $player = $this->player($owner);
        Storage::disk('public')->put('players/AbCdEf123.webp', 'vieja');
        $player->forceFill(['photo' => 'players/AbCdEf123.webp'])->save();
        Sanctum::actingAs($owner);

        $this->upload($player)->assertOk();
        $this->assertSame(["players/{$player->id}.webp"], Storage::disk('public')->files('players'));
    }

    public function test_borrar_definitivamente_al_jugador_borra_su_foto(): void
    {
        Storage::fake('public');
        $owner = $this->user('dueno@example.com');
        $player = $this->player($owner);
        Sanctum::actingAs($owner);
        $this->upload($player)->assertOk();

        $player->fresh()->delete();   // soft delete: la foto se conserva
        Storage::disk('public')->assertExists("players/{$player->id}.webp");
        Player::withTrashed()->find($player->id)->forceDelete();
        $this->assertSame([], Storage::disk('public')->files('players'));
        $this->assertNull(Player::withTrashed()->find($player->id));
    }

    public function test_comando_deja_una_foto_por_jugador_y_borra_las_sobrantes(): void
    {
        Storage::fake('public');
        $disk = Storage::disk('public');
        $owner = $this->user('dueno@example.com');
        $legacy = $this->player($owner, 'Legado');
        $current = $this->player($owner, 'Actual');
        $gone = $this->player($owner, 'Perdida');
        $disk->put('players/RandomLegado.webp', 'legado');
        $disk->put("players/{$current->id}.webp", 'actual');
        $disk->put('players/Reemplazada1.webp', 'sobra');
        $disk->put('players/Reemplazada2.webp', 'sobra');
        $legacy->forceFill(['photo' => 'players/RandomLegado.webp'])->save();
        $current->forceFill(['photo' => "players/{$current->id}.webp"])->save();
        $gone->forceFill(['photo' => 'players/NoExiste.webp'])->save();

        // Simulación: no cambia nada
        $this->artisan('players:cleanup-photos', ['--dry-run' => true])
            ->expectsOutputToContain('[Simulación] 1 foto(s) pasadas a players/{id}.webp, 2 archivo(s) sobrante(s) por borrar, 1 jugador(es)')
            ->assertSuccessful();
        $this->assertCount(4, $disk->files('players'));

        $this->artisan('players:cleanup-photos')->assertSuccessful();
        $files = $disk->files('players');
        sort($files);
        $expected = ["players/{$current->id}.webp", "players/{$legacy->id}.webp"];
        sort($expected);
        $this->assertSame($expected, $files);
        $this->assertSame('legado', $disk->get("players/{$legacy->id}.webp"));
        $this->assertSame("players/{$legacy->id}.webp", $legacy->fresh()->photo);
        $this->assertNull($gone->fresh()->photo);
    }

    public function test_foto_de_tarjeta_desde_la_web_y_limpieza(): void
    {
        Storage::fake('public');
        $disk = Storage::disk('public');
        $owner = $this->user('dueno@example.com');
        $player = $this->player($owner);
        Sanctum::actingAs($owner);

        $this->post("/api/players/{$player->id}/card-photo",
            ['photo' => UploadedFile::fake()->image('tarjeta.jpg', 1000, 1400)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('photo_url', null);
        $this->assertSame("players/{$player->id}-card.webp", $player->fresh()->card_photo);
        $this->assertStringContainsString("players/{$player->id}-card.webp?v=", $player->fresh()->card_photo_url);

        // La limpieza conserva la tarjeta y pasa una tarjeta con nombre viejo a su nombre fijo
        $other = $this->player($owner, 'Otro');
        $disk->put('players/TarjetaVieja.webp', 'vieja');
        $other->forceFill(['card_photo' => 'players/TarjetaVieja.webp'])->save();
        $this->artisan('players:cleanup-photos')->assertSuccessful();
        $files = $disk->files('players');
        sort($files);
        $expected = ["players/{$player->id}-card.webp", "players/{$other->id}-card.webp"];
        sort($expected);
        $this->assertSame($expected, $files);

        // Borrar definitivamente al jugador se lleva también la tarjeta
        $player->forceDelete();
        $this->assertSame(["players/{$other->id}-card.webp"], $disk->files('players'));

        $this->deleteJson("/api/players/{$other->id}/card-photo")->assertOk();
        $this->assertNull($other->fresh()->card_photo);
        $this->assertSame([], $disk->files('players'));
    }

    public function test_rechaza_archivo_que_no_es_imagen_y_jugador_de_otro_usuario(): void
    {
        Storage::fake('public');
        $owner = $this->user('dueno@example.com');
        $player = $this->player($owner);

        Sanctum::actingAs($owner);
        $this->post("/api/players/{$player->id}/photo",
            ['photo' => UploadedFile::fake()->create('doc.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('photo');

        Sanctum::actingAs($this->user('otro@example.com'));
        $this->upload($player)->assertNotFound();
        $this->deleteJson("/api/players/{$player->id}/photo")->assertNotFound();
    }
}
