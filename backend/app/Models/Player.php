<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

class Player extends Model
{
    use BelongsToUser, HasFactory, SoftDeletes;

    protected $fillable = [
        'user_id',
        'first_name',
        'last_name',
        'second_last_name',
        'photo',
        'birthdate',
        'curp',
        'is_active',
    ];

    protected $casts = [
        'birthdate' => 'date:Y-m-d',
        'is_active' => 'boolean',
    ];

    protected $appends = ['photo_url', 'card_photo_url'];

    // Foto de perfil (ver PlayerPhoto): URL pública o null
    protected function photoUrl(): Attribute
    {
        return Attribute::make(get: fn () => self::publicUrl($this->photo));
    }

    // Foto de la tarjeta de temporada (ver PlayerPhoto): URL pública o null
    protected function cardPhotoUrl(): Attribute
    {
        return Attribute::make(get: fn () => self::publicUrl($this->card_photo));
    }

    // El archivo siempre se llama igual, así que la URL lleva su versión (?v=fecha de modificación)
    // para que el navegador no muestre la foto anterior
    private static function publicUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }
        $disk = Storage::disk('public');
        try {
            $version = $disk->lastModified($path);
        } catch (\Throwable) {
            $version = null;
        }

        // Con el dominio de la petición (como los blogs), no con APP_URL: en producción APP_URL
        // es http://localhost:8000 y la foto no cargaba
        return url('storage/'.ltrim($path, '/')).($version ? '?v='.$version : '');
    }

    protected static function booted(): void
    {
        // Al borrar el jugador definitivamente se van también sus fotos
        static::forceDeleted(fn (Player $player) => app(\App\Services\PlayerPhoto::class)->deleteFiles($player));
    }
}
