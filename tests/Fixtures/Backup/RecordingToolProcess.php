<?php

declare(strict_types=1);

namespace Tests\Fixtures\Backup;

use App\Data\Backup\ToolResult;
use App\Services\Backup\Process\ToolProcess;
use Closure;

/**
 * Records each tool run instead of starting a process: the command, the environment,
 * the files the command points at (read while they still exist) and the stdin fed to it.
 * stdout gets the given output, stderr the given lines.
 */
final class RecordingToolProcess extends ToolProcess
{
    /** @var list<array{command: list<string>, env: array<string, string>, files: array<string, string>, input: string}> */
    public array $runs = [];

    /**
     * @param  list<string>  $stderr
     */
    public function __construct(
        public string $stdoutText = "-- dump\n",
        public array $stderr = [],
        public int $exitCode = 0,
    ) {}

    public function run(array $command, array $env, ?iterable $input, Closure $onStderrLine, Closure $check, int $timeoutSeconds, Closure|string|null $stdout = null, array $secrets = []): ToolResult
    {
        $files = [];
        foreach ([...$command, ...array_values($env)] as $value) {
            if (preg_match('/^(?:--[a-z-]+=)?(.+)$/', $value, $match) === 1 && is_file($match[1])) {
                // The file and the others beside it in the work folder (TLS files).
                foreach ([$match[1], ...(glob(dirname($match[1]).DIRECTORY_SEPARATOR.'*') ?: [])] as $file) {
                    $files[$file] = (string) file_get_contents($file);
                }
            }
        }

        $fed = '';
        foreach ($input ?? [] as $chunk) {
            $fed .= $chunk;
        }

        $this->runs[] = ['command' => $command, 'env' => $env, 'files' => $files, 'input' => $fed];
        $check();

        if ($stdout instanceof Closure) {
            $stdout($this->stdoutText);
        } elseif (is_string($stdout)) {
            file_put_contents($stdout, $this->stdoutText);
        }

        $tail = [];
        foreach ($this->stderr as $line) {
            $line = self::scrub($line, $secrets);
            $onStderrLine($line);
            $tail[] = $line;
        }

        return new ToolResult($this->exitCode, $tail);
    }
}
