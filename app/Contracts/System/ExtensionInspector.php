<?php

declare(strict_types=1);

namespace App\Contracts\System;

/**
 * Answers whether a PHP extension is loaded in the running process. Injected so the
 * "missing extension" paths can be tested without changing php.ini.
 */
interface ExtensionInspector
{
    public function isLoaded(string $extension): bool;
}
