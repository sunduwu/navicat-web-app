<?php

/*
 * Router for `php -d extension=... -S host:port -t public .claude/dev-server-router.php`.
 * Equivalent to `php artisan serve`, but lets the dev server load extensions that are
 * not enabled in php.ini (e.g. pdo_pgsql) without modifying php.ini.
 */

chdir(__DIR__.'/../public');

return require __DIR__.'/../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';
