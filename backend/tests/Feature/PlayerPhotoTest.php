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
 * Foto de perfil del jugador desde el modal Editar Jugador (/api/players/{player}/photo).
 */
class PlayerPhotoTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email): User
    {
        return User::create(['name' => $email, 'email' => $email, 'password' => Hash::make('secreto123')]);
    }

    public function test_sube_reemplaza_y_quita_la_foto_desde_el_modal(): void
    {
        Storage::fake('public');
        $owner = $this->user('dueno@example.com');
        $player = Player::create(['user_id' => $owner->id, 'first_name' => 'Christian', 'last_name' => 'Monroy']);
        Sanctum::actingAs($owner);

        $response = $this->post("/api/players/{$player->id}/photo",
            ['photo' => UploadedFile::fake()->image('perfil.jpg', 1000, 800)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('id', $player->id)->assertJsonPath('user.id', $owner->id);
        $first = $player->fresh()->photo;
        Storage::disk('public')->assertExists($first);
        $this->assertStringEndsWith($first, $response->json('photo_url'));

        // El listado de jugadores trae la foto para abrir el modal con ella
        $this->getJson('/api/players')->assertOk()->assertJsonPath('0.photo_url', $response->json('photo_url'));

        $this->post("/api/players/{$player->id}/photo",
            ['photo' => UploadedFile::fake()->image('otra.png', 300, 300)], ['Accept' => 'application/json'])->assertOk();
        Storage::disk('public')->assertMissing($first);

        $this->deleteJson("/api/players/{$player->id}/photo")->assertOk()->assertJsonPath('photo_url', null);
        $this->assertNull($player->fresh()->photo);
    }

    public function test_rechaza_archivo_que_no_es_imagen_y_jugador_de_otro_usuario(): void
    {
        Storage::fake('public');
        $owner = $this->user('dueno@example.com');
        $player = Player::create(['user_id' => $owner->id, 'first_name' => 'Christian', 'last_name' => 'Monroy']);

        Sanctum::actingAs($owner);
        $this->post("/api/players/{$player->id}/photo",
            ['photo' => UploadedFile::fake()->create('doc.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('photo');

        Sanctum::actingAs($this->user('otro@example.com'));
        $this->post("/api/players/{$player->id}/photo",
            ['photo' => UploadedFile::fake()->image('perfil.jpg')], ['Accept' => 'application/json'])
            ->assertNotFound();
        $this->deleteJson("/api/players/{$player->id}/photo")->assertNotFound();
    }
}
