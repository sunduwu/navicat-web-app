<?php

declare(strict_types=1);

namespace App\Services\Backup\Process;

use App\Data\Backup\ToolResult;
use App\Exceptions\Backup\BackupFailedException;
use Closure;
use Generator;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs one engine tool (Phase 9B): an argument array, never a shell string. stdin is
 * fed from an iterable as the tool reads it, stdout goes to a callback or a file, and
 * every stderr line is scrubbed of the given secrets before anything sees it. The check
 * runs several times a second; when it throws, or the time is up, the tool (and on
 * Windows its whole process tree) is stopped.
 */
class ToolProcess
{
    private const TAIL = 50;

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env  Added to the environment; inherited secrets are removed.
     * @param  iterable<string>|null  $input  Fed to stdin.
     * @param  Closure(string): void  $onStderrLine  Gets each scrubbed stderr line.
     * @param  Closure(): void  $check  Throws to stop the tool.
     * @param  (Closure(string): void)|string|null  $stdout  A chunk callback, or a file path to write.
     * @param  list<string>  $secrets  Strings replaced by "[redacted]" in stderr.
     *
     * @throws BackupFailedException when the time is up
     */
    public function run(
        array $command,
        array $env,
        ?iterable $input,
        Closure $onStderrLine,
        Closure $check,
        int $timeoutSeconds,
        Closure|string|null $stdout = null,
        array $secrets = [],
    ): ToolResult {
        $sink = $stdout;
        $handle = null;
        if (is_string($stdout)) {
            $handle = @fopen($stdout, 'wb');
            if ($handle === false) {
                throw new BackupFailedException('disk_write_failed', 'The backup file could not be written.');
            }
            $sink = static function (string $chunk) use ($handle): void {
                if (fwrite($handle, $chunk) !== strlen($chunk)) {
                    throw new BackupFailedException('disk_write_failed', 'The backup file could not be written.');
                }
            };
        }

        $tail = [];
        $partial = '';
        $emit = function (string $line) use (&$tail, $onStderrLine, $secrets): void {
            $line = self::scrub(rtrim($line, "\r"), $secrets);
            if ($line === '') {
                return;
            }
            $tail[] = $line;
            if (count($tail) > self::TAIL) {
                array_shift($tail);
            }
            $onStderrLine($line);
        };

        $process = new Process($command, null, $env + ['PGPASSWORD' => false, 'MYSQL_PWD' => false, 'PGSERVICE' => false]);
        $process->setTimeout($timeoutSeconds);
        if ($input !== null) {
            $process->setInput(self::iterate($input));
        }

        $failure = null;
        try {
            $process->start(static function (string $type, string $buffer) use (&$partial, $emit, $sink): void {
                if ($type === Process::OUT) {
                    if ($sink instanceof Closure) {
                        $sink($buffer);
                    }

                    return;
                }

                $partial .= $buffer;
                while (($position = strpos($partial, "\n")) !== false) {
                    $emit(substr($partial, 0, $position));
                    $partial = substr($partial, $position + 1);
                }
            });

            $lastCheck = 0.0;
            while ($process->isRunning()) {
                $process->checkTimeout();
                if (microtime(true) - $lastCheck >= 0.25) {
                    $lastCheck = microtime(true);
                    $check();
                }
                // Output already handed to the callback is not kept in memory.
                $process->clearOutput();
                $process->clearErrorOutput();
                usleep(20000);
            }
            $process->wait();
        } catch (ProcessTimedOutException) {
            $failure = new BackupFailedException('timeout', 'This took longer than the time allowed.');
        } catch (Throwable $exception) {
            $failure = $exception;
        } finally {
            if ($process->isRunning()) {
                $process->stop(2);
            }
            if ($handle !== null) {
                fclose($handle);
            }
        }

        if ($partial !== '') {
            $emit($partial);
        }
        if ($failure !== null) {
            throw $failure;
        }

        return new ToolResult((int) $process->getExitCode(), $tail);
    }

    /**
     * @param  list<string>  $secrets
     */
    public static function scrub(string $line, array $secrets): string
    {
        foreach ($secrets as $secret) {
            if ($secret !== '') {
                $line = str_replace($secret, '[redacted]', $line);
            }
        }

        return $line;
    }

    /**
     * @param  iterable<string>  $input
     * @return Generator<int, string>
     */
    private static function iterate(iterable $input): Generator
    {
        foreach ($input as $chunk) {
            yield $chunk;
        }
    }
}
