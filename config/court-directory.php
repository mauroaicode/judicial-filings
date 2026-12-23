<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Página pública del directorio
    |--------------------------------------------------------------------------
    |
    | La Rama Judicial publica el directorio dentro de un iframe de Power BI.
    | Azure Front Door bloquea la IP del datacenter. Si el proxy residencial
    | de la Rama está activo (JUDICIAL_BRANCH_PROXY_ENABLED), estas peticiones
    | salen por ese mismo proxy. No hace falta una variable COURT_DIRECTORY_*.
    |
    */

    'source_url' => env(
        'COURT_DIRECTORY_SOURCE_URL',
        'https://www.ramajudicial.gov.co/directorio-cuentas-de-correo-electronico',
    ),

    'timeout' => (int) env('COURT_DIRECTORY_TIMEOUT', 60),

    /*
    | El reporte rechaza ventanas mayores a 30.000 intersecciones.
    */
    'window_count' => (int) env('COURT_DIRECTORY_WINDOW_COUNT', 30000),

    /*
    | Cola propia en Horizon (Redis). Un solo worker escribe los lotes,
    | fuera del comando y del request de admin.
    */
    'queue' => env('COURT_DIRECTORY_QUEUE', 'court-directory'),

    'queue_connection' => env('COURT_DIRECTORY_QUEUE_CONNECTION'),

    'upsert_chunk' => 200,

    'user_agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',

    /*
    |--------------------------------------------------------------------------
    | Mapeo de nombres de despacho a código de despacho (12 dígitos)
    |--------------------------------------------------------------------------
    |
    | En procesos que cambian de despacho (por ejemplo, Juzgados de Ejecución
    | de Sentencias), los primeros 12 dígitos del radicado conservan el juzgado
    | de origen mientras `processes.court` refleja el despacho actual.
    |
    | Las claves se comparan normalizadas (mayúsculas, sin tildes, sin sufijo
    | "(Departamento)" y con espacios colapsados), por lo que aquí se pueden
    | registrar variantes tal como las reporta Justicia XXI / Rama Judicial.
    |
    */
    'court_name_desk_code_overrides' => [
        'Juzgado 001 Civil Municipal de Ejecución de Sentencias de Cali' => '760014303001',
        'Juzgado 002 Civil Municipal de Ejecución de Sentencias de Cali' => '760014303002',
        'Juzgado 003 Civil Municipal de Ejecución de Sentencias de Cali' => '760014303003',
        'Juzgado 004 Civil Municipal de Ejecución de Sentencias de Cali' => '760014303004',
        'Juzgado 005 Civil Municipal de Ejecución de Sentencias de Cali' => '760014303005',
        'Juzgado 006 Civil Municipal de Ejecución de Sentencias de Cali' => '760014303006',
        'Juzgado 007 Civil Municipal de Ejecución de Sentencias de Cali' => '760014303007',
        'Juzgado 008 Civil Municipal de Ejecución de Sentencias de Cali' => '760014303008',
        'Juzgado 009 Civil Municipal de Ejecución de Sentencias de Cali' => '760014303009',
        'Juzgado 010 Civil Municipal de Ejecución de Sentencias de Cali' => '760014303010',
        'Juzgado 001 Civil del Circuito de Ejecución de Sentencias de Cali' => '760013403001',
        'Juzgado 002 Civil del Circuito de Ejecución de Sentencias de Cali' => '760013403002',
        'Juzgado 702 de Ejecución Civil del Circuito de Cali' => '760013403002',
        'Juzgado 003 Civil del Circuito de Ejecución de Sentencias de Cali' => '760013403003',
    ],

];
