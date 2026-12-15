<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Tournament extends Model
{
    use BelongsToUser, HasFactory, SoftDeletes;

    protected $fillable = [
        'user_id',
        'name',
        'games_per_series',
        'schedule_draft',
        'is_active',
        'is_public',
    ];

    // El borrador del calendario solo se lee por su endpoint
    protected $hidden = ['schedule_draft'];

    protected $casts = [
        'games_per_series' => 'integer',
        'schedule_draft' => 'array',
        'is_active' => 'boolean',
        'is_public' => 'boolean',
    ];

    // Valores permitidos para los juegos de cada serie
    public const GAMES_PER_SERIES_OPTIONS = [1, 2, 3];

    // Equipos inscritos, en el orden en que se agregaron
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'tournament_team')->withTimestamps()->orderBy('tournament_team.id');
    }

    public function games(): HasMany
    {
        return $this->hasMany(Game::class);
    }

    // La temporada ya empezó cuando el torneo tiene al menos un partido: quitar a un jugador es una baja
    public function hasStarted(): bool
    {
        return $this->games()->exists();
    }

    public function rosterMovements(): HasMany
    {
        return $this->hasMany(RosterMovement::class);
    }
}
