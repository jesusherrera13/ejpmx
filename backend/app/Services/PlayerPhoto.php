<?php

namespace App\Services;

use App\Models\Player;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Fotos del jugador (las suben el modal Editar Jugador y el Game Stats de la web, y The Perfect Boxscore):
 *
 *  - "photo": foto de perfil (vista Juego del Game Stats), players/{id}.webp, 540×660.
 *  - "card":  foto de la tarjeta de temporada (vista Temporada), players/{id}-card.webp, 600×840.
 *
 * Una sola foto de cada tipo por jugador para cuidar el espacio del servidor: siempre el mismo archivo
 * (vertical, recortada al centro, en WebP), que se sobrescribe al cambiarla y se borra al quitarla. Como
 * la URL no cambia, la URL pública lleva la versión (?v=fecha del archivo) para que el navegador no
 * muestre la foto anterior.
 */
class PlayerPhoto
{
    public const DIRECTORY = 'players';

    public const PHOTO = 'photo';

    public const CARD = 'card';

    // Tipo => [columna, sufijo del archivo, ancho, alto]
    public const KINDS = [
        self::PHOTO => ['photo', '', 540, 660],            // vertical como la ventana Game Stats de la app (180×220)
        self::CARD => ['card_photo', '-card', 600, 840],   // vertical 5:7 como la tarjeta de temporada
    ];

    // Medidas de la foto de perfil
    public const WIDTH = 540;

    public const HEIGHT = 660;

    // Regla de validación del archivo (15 MB: fotos de celular sin reducir)
    public const RULE = 'required|image|mimes:jpg,jpeg,png,webp,bmp,gif|max:15360';

    public function __construct(private ImageOptimizer $optimizer) {}

    // Archivo de la foto del jugador de ese tipo (el único que puede tener)
    public static function pathFor(Player $player, string $kind = self::PHOTO): string
    {
        return self::DIRECTORY.'/'.$player->id.self::KINDS[$kind][1].'.webp';
    }

    public static function column(string $kind): string
    {
        return self::KINDS[$kind][0];
    }

    public function store(Player $player, UploadedFile $file, string $kind = self::PHOTO): Player
    {
        [$column, , $width, $height] = self::KINDS[$kind];
        $path = self::pathFor($player, $kind);
        $old = $player->{$column};
        $this->optimizer->storeCover($file, self::DIRECTORY, $width, $height, 'public', $path);
        // Fotos guardadas antes con otro nombre: se borran al reemplazarlas
        if ($old && $old !== $path) {
            Storage::disk('public')->delete($old);
        }
        $player->forceFill([$column => $path])->save();

        return $player;
    }

    public function delete(Player $player, string $kind = self::PHOTO): Player
    {
        $this->deleteFiles($player, $kind);
        $column = self::column($kind);
        if ($player->{$column} !== null) {
            $player->forceFill([$column => null])->save();
        }

        return $player;
    }

    // Borra los archivos de la foto (de un tipo o de todos) sin tocar el registro: también sirve al
    // borrar el jugador definitivamente
    public function deleteFiles(Player $player, ?string $kind = null): void
    {
        $files = [];
        foreach ($kind ? [$kind] : array_keys(self::KINDS) as $k) {
            $files[] = $player->{self::column($k)};
            $files[] = self::pathFor($player, $k);
        }
        Storage::disk('public')->delete(array_values(array_unique(array_filter($files))));
    }

    /**
     * Deja una sola foto de cada tipo por jugador: pasa las guardadas con otro nombre a su nombre fijo y
     * borra de players/ los archivos que ningún jugador usa (fotos reemplazadas, de jugadores sin foto, etc.).
     *
     * @return array{renamed: int, deleted: int, missing: int, files: list<string>}
     */
    public function cleanup(bool $dryRun = false): array
    {
        $disk = Storage::disk('public');
        $result = ['renamed' => 0, 'deleted' => 0, 'missing' => 0, 'files' => []];
        $keep = [];  // archivos que quedan en uso (con su nombre fijo)

        foreach (self::KINDS as $kind => [$column]) {
            // Incluye eliminados (soft delete): conservan sus fotos mientras exista el registro
            Player::withTrashed()->whereNotNull($column)->orderBy('id')
                ->each(function (Player $player) use ($disk, $dryRun, $kind, $column, &$result, &$keep) {
                    $path = self::pathFor($player, $kind);
                    $current = $player->{$column};
                    if (! $disk->exists($current)) {
                        $result['missing']++;
                        if (! $dryRun) {
                            $player->forceFill([$column => null])->saveQuietly();
                        }

                        return;
                    }
                    $keep[$path] = true;
                    if ($current === $path) {
                        return;
                    }
                    $result['renamed']++;
                    // En simulación el archivo viejo sigue ahí con su nombre: no es sobrante
                    $keep[$current] = $dryRun;
                    if (! $dryRun) {
                        $disk->delete($path);
                        $disk->move($current, $path);
                        $player->forceFill([$column => $path])->saveQuietly();
                    }
                });
        }

        foreach ($disk->files(self::DIRECTORY) as $file) {
            if (! empty($keep[$file])) {
                continue;
            }
            $result['deleted']++;
            $result['files'][] = $file;
            if (! $dryRun) {
                $disk->delete($file);
            }
        }

        return $result;
    }
}
