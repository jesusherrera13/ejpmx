<?php

namespace App\Console\Commands;

use App\Services\PlayerPhoto;
use Illuminate\Console\Command;

/**
 * Deja una sola foto de perfil (players/{id}.webp) y una de tarjeta (players/{id}-card.webp) por jugador
 * y borra las sobrantes:
 * fotos reemplazadas antes de que el nombre fuera fijo, de jugadores sin foto, etc.
 *
 *   php artisan players:cleanup-photos --dry-run   (solo muestra qué haría)
 *   php artisan players:cleanup-photos
 */
class CleanupPlayerPhotos extends Command
{
    protected $signature = 'players:cleanup-photos {--dry-run : Solo muestra lo que haría, sin cambiar nada}';

    protected $description = 'Deja una sola foto de perfil y de tarjeta por jugador y borra las fotos que ya no se usan';

    public function handle(PlayerPhoto $photos): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $photos->cleanup($dryRun);

        foreach ($result['files'] as $file) {
            $this->line(($dryRun ? 'Se borraría: ' : 'Borrada: ').$file);
        }
        $this->info(sprintf(
            '%s%d foto(s) pasadas a players/{id}.webp, %d archivo(s) sobrante(s) %s, %d jugador(es) con foto inexistente %s.',
            $dryRun ? '[Simulación] ' : '',
            $result['renamed'],
            $result['deleted'],
            $dryRun ? 'por borrar' : 'borrados',
            $result['missing'],
            $dryRun ? 'por limpiar' : 'limpiados',
        ));

        return self::SUCCESS;
    }
}
