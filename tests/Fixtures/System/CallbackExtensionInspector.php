<?php

declare(strict_types=1);

namespace Tests\Fixtures\System;

use App\Contracts\System\ExtensionInspector;
use Closure;

/**
 * Test double reporting extension availability through a callback, so tests can
 * simulate a missing PHP extension without changing the runtime.
 */
final class CallbackExtensionInspector implements ExtensionInspector
{
    /**
     * @param  Closure(string): bool  $isLoaded
     */
    public function __construct(private readonly Closure $isLoaded) {}

    public function isLoaded(string $extension): bool
    {
        return ($this->isLoaded)($extension);
    }
}
