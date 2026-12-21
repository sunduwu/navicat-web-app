<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Services\Backup\Process\ToolWorkspace;
use InvalidArgumentException;
use Tests\TestCase;

class ToolWorkspaceTest extends TestCase
{
    public function test_workspace_file_names_are_restricted(): void
    {
        $workspace = ToolWorkspace::create(storage_path('framework/testing/dbstudio_it_work'));

        try {
            foreach (['../x', 'a/b', 'A.cnf', ''] as $name) {
                try {
                    $workspace->file($name, 'x');
                    $this->fail("Accepted {$name}");
                } catch (InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
            $this->assertFileExists($workspace->file('ssl-ca.pem', 'x'));
        } finally {
            $workspace->destroy();
            $workspace->destroy();
        }
        $this->assertDirectoryDoesNotExist($workspace->path);
    }
}
