<?php

namespace App\Services;

use App\Models\Player;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Foto de perfil del jugador (la suben el modal Editar Jugador de la web y The Perfect Boxscore).
 *
 * Una sola foto por jugador para cuidar el espacio del servidor: siempre el mismo archivo,
 * players/{id}.webp (vertical, recortada al centro, en WebP), que se sobrescribe al cambiarla y
 * se borra al quitarla. Como la URL no cambia, photo_url lleva la versión (?v=fecha del archivo)
 * para que el navegador no muestre la foto anterior.
 */
class PlayerPhoto
{
    public const DIRECTORY = 'players';

    // Vertical como en la ventana Game Stats de la app (180×220)
    public const WIDTH = 540;

    public const HEIGHT = 660;

    // Regla de validación del archivo (15 MB: fotos de celular sin reducir)
    public const RULE = 'required|image|mimes:jpg,jpeg,png,webp,bmp,gif|max:15360';

    public function __construct(private ImageOptimizer $optimizer) {}

    // Archivo de la foto del jugador (el único que puede tener)
    public static function pathFor(Player $player): string
    {
        return self::DIRECTORY.'/'.$player->id.'.webp';
    }

    public function store(Player $player, UploadedFile $file): Player
    {
        $path = self::pathFor($player);
        $old = $player->photo;
        $this->optimizer->storeCover($file, self::DIRECTORY, self::WIDTH, self::HEIGHT, 'public', $path);
        // Fotos guardadas antes con otro nombre: se borran al reemplazarlas
        if ($old && $old !== $path) {
            Storage::disk('public')->delete($old);
        }
        $player->forceFill(['photo' => $path])->save();

        return $player;
    }

    public function delete(Player $player): Player
    {
        $this->deleteFiles($player);
        if ($player->photo !== null) {
            $player->forceFill(['photo' => null])->save();
        }

        return $player;
    }

    // Borra el archivo de la foto (sin tocar el registro: también sirve al borrar el jugador definitivamente)
    public function deleteFiles(Player $player): void
    {
        Storage::disk('public')->delete(array_values(array_unique(array_filter([$player->photo, self::pathFor($player)]))));
    }

    /**
     * Deja una sola foto por jugador: pasa las guardadas con otro nombre a players/{id}.webp y borra
     * de players/ los archivos que ningún jugador usa (fotos reemplazadas, de jugadores sin foto, etc.).
     *
     * @return array{renamed: int, deleted: int, missing: int, files: list<string>}
     */
    public function cleanup(bool $dryRun = false): array
    {
        $disk = Storage::disk('public');
        $result = ['renamed' => 0, 'deleted' => 0, 'missing' => 0, 'files' => []];

        // Incluye eliminados (soft delete): conservan su foto mientras exista el registro
        Player::withTrashed()->whereNotNull('photo')->orderBy('id')->each(function (Player $player) use ($disk, $dryRun, &$result) {
            $path = self::pathFor($player);
            if ($player->photo === $path) {
                if (! $disk->exists($path)) {
                    $result['missing']++;
                    if (! $dryRun) {
                        $player->forceFill(['photo' => null])->saveQuietly();
                    }
                }

                return;
            }
            if (! $disk->exists($player->photo)) {
                $result['missing']++;
                if (! $dryRun) {
                    $player->forceFill(['photo' => null])->saveQuietly();
                }

                return;
            }
            $result['renamed']++;
            if (! $dryRun) {
                $disk->delete($path);
                $disk->move($player->photo, $path);
                $player->forceFill(['photo' => $path])->saveQuietly();
            }
        });

        $used = Player::withTrashed()->whereNotNull('photo')->pluck('photo')->flip();
        foreach ($disk->files(self::DIRECTORY) as $file) {
            // En simulación, los que se renombrarían ya cuentan como usados
            $keep = $used->has($file) || ($dryRun && preg_match('#^'.self::DIRECTORY.'/(\d+)\.webp$#', $file, $m)
                && Player::withTrashed()->whereKey($m[1])->whereNotNull('photo')->exists());
            if (! $keep) {
                $result['deleted']++;
                $result['files'][] = $file;
                if (! $dryRun) {
                    $disk->delete($file);
                }
            }
        }

        return $result;
    }
}
