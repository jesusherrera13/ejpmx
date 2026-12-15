<?php

namespace App\Http\Controllers;

use App\Models\RosterMovement;
use App\Models\Tournament;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Bitácora de altas y bajas de equipos y jugadores en un torneo, de la más reciente a la más antigua.
 */
class RosterMovementController extends Controller
{
    public function index(Request $request, Tournament $tournament)
    {
        $this->ensureOwner($tournament);

        $filters = $request->validate([
            'team_id' => 'nullable|integer',
            'player_id' => 'nullable|integer',
            'movement' => ['nullable', Rule::in(RosterMovement::MOVEMENTS)],
            // player = solo jugadores, team = solo equipos
            'subject' => 'nullable|in:player,team',
        ]);

        $movements = $tournament->rosterMovements()
            ->with([
                'team:id,name,short_name,abbreviation',
                'player:id,first_name,last_name,second_last_name,curp',
                'user:id,name',
            ])
            ->when($filters['team_id'] ?? null, fn ($q, $id) => $q->where('team_id', $id))
            ->when($filters['player_id'] ?? null, fn ($q, $id) => $q->where('player_id', $id))
            ->when($filters['movement'] ?? null, fn ($q, $movement) => $q->where('movement', $movement))
            ->when(($filters['subject'] ?? null) === 'player', fn ($q) => $q->whereNotNull('player_id'))
            ->when(($filters['subject'] ?? null) === 'team', fn ($q) => $q->whereNull('player_id'))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->get();

        return response()->json($movements);
    }
}
