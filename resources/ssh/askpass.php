<?php

/*
 * SSH_ASKPASS helper for SSH tunnels (Phase 8B).
 *
 * ssh runs it when it needs the password or the key passphrase. The secret is in the
 * environment of this ssh process only (DBSTUDIO_SSH_SECRET), never on a command line.
 * It answers once: a second prompt means the secret was wrong, and failing at once stops
 * ssh from asking again.
 */

declare(strict_types=1);

$marker = getenv('DBSTUDIO_SSH_ASKED');
$secret = getenv('DBSTUDIO_SSH_SECRET');

if (! is_string($marker) || $marker === '' || ! is_string($secret)) {
    exit(1);
}

$handle = @fopen($marker, 'x');

if ($handle === false) {
    exit(1);
}

fclose($handle);
fwrite(STDOUT, $secret."\n");
exit(0);
