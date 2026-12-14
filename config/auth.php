<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | This option controls the default authentication "guard" and password
    | reset options for your application. You may change these defaults
    | as required, but they're a perfect start for most applications.
    |
    */

    'defaults' => [
        'guard' => 'web',
        'passwords' => 'users',
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Guards
    |--------------------------------------------------------------------------
    |
    | Next, you may define every authentication guard for your application.
    | Of course, a great default configuration has been defined for you
    | here which uses session storage and the Eloquent user provider.
    |
    | All authentication drivers have a user provider. This defines how the
    | users are actually retrieved out of your database or other storage
    | mechanisms used by this application to persist your user's data.
    |
    | Supported: "session", "token"
    |
    */

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
        'api' => [
            'driver' => 'passport',
            'provider' => 'resort-admins',
            'hash' => false,
        ],
        'admin' => [
            'driver' => 'session',
            'provider' => 'admins',
        ],
        'resort-admin' => [
            'driver' => 'session',
            'provider' => 'resort-admins',
        ],
        'shopkeeper' => [
            'driver' => 'session',
            'provider' => 'shopkeeper',
        ],
        // Third-party/agency clinic doctor — mobile-app only, never an
        // Employee row. Same Passport personal-access-token pattern as
        // 'api' (createToken() on login, no OAuth client/password-grant
        // setup needed), just a separate provider so this identity never
        // resolves through the resort-admins/Employee tables.
        'temp-clinic-doctor' => [
            'driver' => 'passport',
            'provider' => 'temporary-clinic-doctors',
            'hash' => false,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User Providers
    |--------------------------------------------------------------------------
    |
    | All authentication drivers have a user provider. This defines how the
    | users are actually retrieved out of your database or other storage
    | mechanisms used by this application to persist your user's data.
    |
    | If you have multiple user tables or models you may configure multiple
    | sources which represent each model / table. These sources may then
    | be assigned to any extra authentication guards you have defined.
    |
    | Supported: "database", "eloquent"
    |
    */

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => App\Models\Users::class,
        ],
        'admins' => [
            'driver' => 'eloquent',
            'model' => App\Models\Admin::class,
        ],
        'resort-admins' => [
            'driver' => 'eloquent',
            'model' => App\Models\ResortAdmin::class,
        ],
        'shopkeeper'=> [
            'driver' => 'eloquent',
            'model' => App\Models\Shopkeeper::class,
        ],
        'temporary-clinic-doctors' => [
            'driver' => 'eloquent',
            'model' => App\Models\TemporaryClinicDoctor::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Resetting Passwords
    |--------------------------------------------------------------------------
    |
    | You may specify multiple password reset configurations if you have more
    | than one user table or model in the application and you want to have
    | separate password reset settings based on the specific user types.
    |
    | The expire time is the number of minutes that the reset token should be
    | considered valid. This security feature keeps tokens short-lived so
    | they have less time to be guessed. You may change this as needed.
    |
    */

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => 'password_resets',
            'expire' => 60,
            'throttle' => 60,
        ],
        'admins' => [
            'provider' => 'admins',
            'table' => 'admins_password_resets',
            'expire' => 60,
        ],
        'resort-admin' => [
            'provider' => 'resort-admins',
            'table' => 'resort_admin_password_resets',
            'expire' => 60,
            'throttle' => 60,
        ],
        'shopkeeper' => [
            'provider' => 'shopkeeper',
            'table' => 'shopkeeper_password_resets',
            'expire' => 60,
            'throttle' => 60,
        ],
        // Set-password link for a temporary clinic doctor (HR create/reset,
        // TemporaryClinicDoctorCredentials). 24h: an agency doctor may not
        // read the email within the hour the portal users get.
        'temp-clinic-doctor' => [
            'provider' => 'temporary-clinic-doctors',
            'table' => 'temp_clinic_doctor_password_resets',
            'expire' => 1440,
            'throttle' => 60,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Confirmation Timeout
    |--------------------------------------------------------------------------
    |
    | Here you may define the amount of seconds before a password confirmation
    | times out and the user is prompted to re-enter their password via the
    | confirmation screen. By default, the timeout lasts for three hours.
    |
    */

    'password_timeout' => 10800,

    'remember' => [
        'expire' => 120, // 30 days
    ],

];
