<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sólo deja pasar las solicitudes que se identifican como The Perfect Boxscore
 * (encabezado X-Client, ver config/boxscore.php).
 */
class EnsureBoxscoreClient
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->header(config('boxscore.client_header')) !== config('boxscore.client_id')) {
            return response()->json(['message' => 'Cliente no autorizado.'], 403);
        }

        return $next($request);
    }
}
