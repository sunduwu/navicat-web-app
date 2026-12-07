<?php

declare(strict_types=1);

namespace App\Support\System;

use App\Contracts\System\ExtensionInspector;

final class RuntimeExtensionInspector implements ExtensionInspector
{
    public function isLoaded(string $extension): bool
    {
        return extension_loaded($extension);
    }
}
