<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Monolog\Handler\NullHandler;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Keep test runs out of the real audit log.
        config(['logging.channels.audit' => ['driver' => 'monolog', 'handler' => NullHandler::class]]);
    }
}
