<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Blind index key (Ley 1581 / SEC-02)
    |--------------------------------------------------------------------------
    |
    | Independent HMAC-SHA256 key used to build deterministic *_hash columns
    | and search token hashes over encrypted attributes. Must differ from
    | APP_KEY and must never be committed to version control.
    |
    */

    'blind_index_key' => env('BLIND_INDEX_KEY'),

    /*
    |--------------------------------------------------------------------------
    | API Client Key (Optional V2 client authorization layer)
    |--------------------------------------------------------------------------
    |
    | When configured, routes protected by the `api.client_key` middleware
    | require this shared secret in the configured header (default: X-App-Key).
    |
    */

    'api_client_key' => env('API_CLIENT_KEY'),

    'api_client_key_header' => env('API_CLIENT_KEY_HEADER', 'X-App-Key'),

];
