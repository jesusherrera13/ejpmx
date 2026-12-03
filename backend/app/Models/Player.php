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

    // Foto (la sube The Perfect Boxscore): URL pública o null
    protected function photoUrl(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->photo ? url(Storage::url($this->photo)) : null,
        );
    }
}
