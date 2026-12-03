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

    protected $appends = ['photo_url'];

    // Foto de perfil (ver PlayerPhoto): URL pública o null. El archivo siempre se llama igual, así que
    // lleva su versión (?v=fecha de modificación) para que el navegador no muestre la anterior
    protected function photoUrl(): Attribute
    {
        return Attribute::make(
            get: function () {
                if (! $this->photo) {
                    return null;
                }
                $disk = Storage::disk('public');
                try {
                    $version = $disk->lastModified($this->photo);
                } catch (\Throwable) {
                    $version = null;
                }

                return url($disk->url($this->photo)).($version ? '?v='.$version : '');
            },
        );
    }

    protected static function booted(): void
    {
        // Al borrar el jugador definitivamente se va también su foto
        static::forceDeleted(fn (Player $player) => app(\App\Services\PlayerPhoto::class)->deleteFiles($player));
    }
}
