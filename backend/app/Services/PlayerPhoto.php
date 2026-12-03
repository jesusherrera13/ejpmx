<?php

namespace App\Services;

use App\Models\Player;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Foto de perfil del jugador (la suben el modal Editar Jugador de la web y The Perfect Boxscore).
 * Se guarda vertical, recortada al centro, en WebP (disco public, players/); la anterior se borra.
 */
class PlayerPhoto
{
    // Vertical como en la ventana Game Stats de la app (180×220)
    public const WIDTH = 540;

    public const HEIGHT = 660;

    // Regla de validación del archivo (15 MB: fotos de celular sin reducir)
    public const RULE = 'required|image|mimes:jpg,jpeg,png,webp,bmp,gif|max:15360';

    public function __construct(private ImageOptimizer $optimizer) {}

    public function store(Player $player, UploadedFile $file): Player
    {
        $old = $player->photo;
        $player->update(['photo' => $this->optimizer->storeCover($file, 'players', self::WIDTH, self::HEIGHT)]);
        if ($old) {
            Storage::disk('public')->delete($old);
        }

        return $player;
    }

    public function delete(Player $player): Player
    {
        if ($player->photo) {
            Storage::disk('public')->delete($player->photo);
            $player->update(['photo' => null]);
        }

        return $player;
    }
}
