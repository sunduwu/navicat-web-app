<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Local development helpers
|--------------------------------------------------------------------------
|
| Used only by Database\Seeders\DatabaseSeeder, which refuses to run in
| production. Leave DEV_ADMIN_PASSWORD empty outside local development.
|
*/

return [

    'admin' => [
        'email' => env('DEV_ADMIN_EMAIL', 'admin@dbstudio.test'),
        'password' => env('DEV_ADMIN_PASSWORD', ''),
    ],

];
