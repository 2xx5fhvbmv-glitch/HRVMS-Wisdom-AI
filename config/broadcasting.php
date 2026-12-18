<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Broadcaster
    |--------------------------------------------------------------------------
    |
    | This option controls the default broadcaster that will be used by the
    | framework when an event needs to be broadcast. You may set this to
    | any of the connections defined in the "connections" array below.
    |
    | Supported: "pusher", "ably", "redis", "log", "null"
    |
    */

    // BROADCAST_DRIVER as before; BROADCAST_CONNECTION (Laravel 11+ name) is read only when BROADCAST_DRIVER is unset,
    // so an existing .env resolves exactly as it did. On-prem: reverb + the REVERB_* values below (docs/on-prem-install.md).
    'default' => env('BROADCAST_DRIVER', env('BROADCAST_CONNECTION', 'null')),

    /*
    |--------------------------------------------------------------------------
    | Broadcast Connections
    |--------------------------------------------------------------------------
    |
    | Here you may define all of the broadcast connections that will be used
    | to broadcast events to other systems or over websockets. Samples of
    | each available type of connection are provided inside this array.
    |
    */

    'connections' => [

        'pusher' => [
            'driver' => 'pusher',
            'key' => env('PUSHER_APP_KEY'),
            'secret' => env('PUSHER_APP_SECRET'),
            'app_id' => env('PUSHER_APP_ID'),
            'options' => [
                'cluster' => env('PUSHER_APP_CLUSTER'),
                'scheme'  => env('PUSHER_SCHEME', 'https'),
                'useTLS'  => env('PUSHER_SCHEME', 'https') === 'https',
                'host'    => env('PUSHER_HOST', '127.0.0.1'),
                'port'    => env('PUSHER_PORT', 6001),
            ]
        ],
        // Laravel Reverb (or any Pusher-protocol server, e.g. soketi) for installs without Pusher cloud.
        'reverb' => [
            'driver' => 'reverb',
            'key' => env('REVERB_APP_KEY'),
            'secret' => env('REVERB_APP_SECRET'),
            'app_id' => env('REVERB_APP_ID'),
            'options' => [
                'host' => env('REVERB_HOST', '127.0.0.1'),
                'port' => (int) env('REVERB_PORT', 8080),
                'scheme' => env('REVERB_SCHEME', 'http'),
                'useTLS' => env('REVERB_SCHEME', 'http') === 'https',
            ],
            // What the browser connects to (often the public host behind nginx), defaults to the server values.
            'client' => [
                'host' => env('REVERB_CLIENT_HOST', env('REVERB_HOST', '127.0.0.1')),
                'port' => (int) env('REVERB_CLIENT_PORT', env('REVERB_PORT', 8080)),
                'scheme' => env('REVERB_CLIENT_SCHEME', env('REVERB_SCHEME', 'http')),
            ],
        ],
        'ably' => [
            'driver' => 'ably',
            'key' => env('ABLY_KEY'),
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => 'default',
        ],

        'log' => [
            'driver' => 'log',
        ],

        'null' => [
            'driver' => 'null',
        ],
        'options' => [
        'cluster' => 'ap2',
        'useTLS' => true
        ],
    ],

];