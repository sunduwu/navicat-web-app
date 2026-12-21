<?php

declare(strict_types=1);

// A stand-in for an engine tool in ToolProcess tests: prints its arguments and the
// names of its environment variables, echoes a line holding a secret on stderr, copies
// stdin to stdout, and sleeps when asked.
$mode = $argv[1] ?? 'echo';

if ($mode === 'sleep') {
    sleep(30);
    exit(0);
}

fwrite(STDOUT, 'ARGS '.json_encode(array_slice($argv, 1)).PHP_EOL);
fwrite(STDOUT, 'ENV '.json_encode(array_keys(getenv())).PHP_EOL);
fwrite(STDERR, 'connecting with password '.(getenv('FAKE_SECRET') ?: 'none').PHP_EOL);
fwrite(STDERR, 'second line'.PHP_EOL);

while (($line = fgets(STDIN)) !== false) {
    fwrite(STDOUT, 'IN '.$line);
}

exit($mode === 'fail' ? 3 : 0);
