<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Database Engine Drivers
|--------------------------------------------------------------------------
|
| Maps a DatabaseType value to a class implementing
| App\Contracts\Database\DatabaseDriverInterface. Drivers live in
| app/Drivers/<Engine>/ and are added phase by phase (CLAUDE.md §20).
|
| No drivers are registered in Phase 1 — the UI reports every engine as
| "planned" until its real implementation lands.
|
| Example (Phase 2):
|   App\Enums\DatabaseType::MySQL->value => App\Drivers\MySQL\MySQLDriver::class,
|
*/

return [

    'drivers' => [
        //
    ],

];
