<?php

/*
|--------------------------------------------------------------------------
| Cliente externo: The Perfect Boxscore (app de escritorio)
|--------------------------------------------------------------------------
|
| La app se identifica con el encabezado X-Client. Sólo separa su tráfico del
| de la web (no es un secreto): la seguridad la dan el usuario, la contraseña
| y el token de Sanctum con la habilidad "boxscore".
|
*/

return [
    'client_header' => 'X-Client',
    'client_id' => env('BOXSCORE_CLIENT_ID', 'the-perfect-boxscore'),
    'token_name' => 'the-perfect-boxscore',
    'token_ability' => 'boxscore',
    // Vigencia del token en minutos (una jornada de partidos)
    'token_minutes' => (int) env('BOXSCORE_TOKEN_MINUTES', 720),
];
