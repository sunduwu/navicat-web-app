<?php

declare(strict_types=1);

namespace App\Services\Database\Ssh;

use SensitiveParameter;

/**
 * The environment the ssh client runs with: the system variables it needs, our own
 * variables, and nothing else.
 *
 * Left to Symfony Process, a child inherits a different environment per SAPI: the whole
 * process environment under the CLI (with every .env value Laravel put there, secrets
 * included), but only what $_SERVER also has under PHP-FPM and the built-in server, where
 * Windows ssh.exe then exits at once without a word. Naming every variable makes it the
 * same everywhere; a false value removes an inherited one.
 */
final class SshEnvironment
{
    /** What ssh (and the askpass helper) needs from the system, on Windows and elsewhere. */
    private const PASSED = [
        'PATH', 'PATHEXT', 'SYSTEMROOT', 'SYSTEMDRIVE', 'WINDIR', 'COMSPEC',
        'TEMP', 'TMP', 'TMPDIR', 'USERPROFILE', 'HOMEDRIVE', 'HOMEPATH', 'USERNAME', 'USERDOMAIN',
        'APPDATA', 'LOCALAPPDATA', 'PROGRAMDATA', 'PROGRAMFILES', 'NUMBER_OF_PROCESSORS', 'PROCESSOR_ARCHITECTURE',
        'HOME', 'USER', 'LOGNAME', 'LANG', 'LC_ALL', 'LC_CTYPE',
    ];

    /**
     * @param  array<string, string>  $environment  The real process environment (getenv()).
     * @param  array<string, string>  $own  Variables set for this child; they win.
     * @return array<string, string|false>
     */
    public static function forChild(#[SensitiveParameter] array $environment, #[SensitiveParameter] array $own): array
    {
        $child = [];

        foreach ($environment as $name => $value) {
            $child[$name] = in_array(strtoupper($name), self::PASSED, true) ? $value : false;
        }

        foreach ($own as $name => $value) {
            foreach (array_keys($child) as $existing) {
                if (strcasecmp($existing, $name) === 0) {
                    unset($child[$existing]);
                }
            }

            $child[$name] = $value;
        }

        return $child;
    }

    /**
     * @param  array<string, string>  $own
     * @return array<string, string|false>
     */
    public static function current(#[SensitiveParameter] array $own = []): array
    {
        return self::forChild(getenv(), $own);
    }
}
