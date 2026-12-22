<?php

declare(strict_types=1);

namespace App\Support\Sql;

/**
 * Hides secrets in what the server monitor shows: other people's query texts and the
 * server's variables.
 *
 * On top of SqlSecretRedactor, everything after the word that announces a secret is cut
 * from statements about accounts and credentials. That covers text the server cut in the
 * middle of a password and forms the redactor does not know (SQL Server, Oracle). It
 * hides too much rather than too little. The same goes for a secret that names itself in
 * any other text (ANYWHERE). Best effort: a secret that nothing announces, such as a
 * value in INSERT … VALUES, cannot be recognised.
 */
final class MonitorMask
{
    public const MASK = '********';

    private const SECRET_WORDS = '(?:PASSWORD|IDENTIFIED|SECRET|CREDENTIAL)';

    /** A statement that may set a secret: at the start of the text or after a semicolon… */
    private const STATEMENT = '(?:\A|;)(?:\s|--[^\n]*+(?:\n|\z)|\/\*.*?\*\/)*+(?:CREATE|ALTER|SET|GRANT|CHANGE|OPEN|BACKUP|RESTORE)\b';

    /** …or one about an account anywhere (inside a block or an IF). */
    private const ACCOUNT = '\b(?:CREATE|ALTER)\s++(?:OR\s++REPLACE\s++)?(?:USER|ROLE|GROUP|LOGIN|APPLICATION\s++ROLE|CREDENTIAL)\b';

    /** Names of a secret, also inside longer ones (MASTER_PASSWORD, AWS_SECRET_ACCESS_KEY). */
    private const NAMES = '(?:PASSWORD|PASSWD|PWD|PASSPHRASE|SECRET\w*|CREDENTIALS|(?:ACCESS|ACCOUNT|API)_?KEY|(?:AUTH|SESSION|ACCESS)_?TOKEN)';

    /**
     * Where a secret follows whatever the statement is, also inside its strings:
     * a name with a quoted value (or an unquoted one without spaces, as in connection
     * strings; placeholders are none), IDENTIFIED BY, a URL with a password, and the
     * procedures that take one by position.
     */
    private const ANYWHERE = [
        self::NAMES.'["\'\]`]?(?:\s*+(?:=>|:=|=|:|\()?\s*+(?:[NE]|U&|_\w+\s*+)?["\']|\s*+=\s*+(?:\$\w*+\$|0x)|=(?!\?(?:[\s,;)]|\z)|\$\d++(?:[\s,;)]|\z))(?=[^\s"\']))',
        '\bIDENTIFIED\s++(?:BY|AS|VIA|WITH)\b',
        '\bSET\s++PASSWORD\s++FOR\b',
        self::URL,
        '\b(?:sp_addlogin|sp_password|sp_addlinkedsrvlogin|sp_addapprole|sp_setapprole|sp_approlepassword|CREATE_CREDENTIAL)\b',
    ];

    /** Up to the password; the @ after it may have been cut off. */
    private const URL = ':\/\/[^\s\/:@\'"]*+:(?=[^\s\/\'"@]*+(?:@|\z))';

    private const VARIABLE = '/passw(?:or)?d$|secret|token$|credential|conninfo|connection_?string$|dsn$|passphrase|_command$|(?:^|[._])(?:api|private|encryption|jwt|signing|access|account|master|shared)_?key$|(?:^|[._])(?:database|db|redis|mongo(?:db)?|amqp)_?ur[il]$|sst_auth$|^wsrep_provider_options$/i';

    public static function query(string $sql): string
    {
        $sql = SqlSecretRedactor::redact($sql);

        $about = '[^;]*?\b'.self::SECRET_WORDS.'\b(?=\s*+\S)';

        return self::cut($sql, [self::STATEMENT.$about, self::ACCOUNT.$about, ...self::ANYWHERE]);
    }

    /**
     * Hides everything after the first match of each pattern.
     *
     * @param  list<string>  $patterns
     */
    private static function cut(string $sql, array $patterns): string
    {
        foreach ($patterns as $pattern) {
            $found = preg_match('/'.$pattern.'/is', $sql, $match, PREG_OFFSET_CAPTURE);

            if ($found === false) {
                // The pattern could not be decided: show nothing rather than a secret.
                return self::MASK;
            }
            if ($found === 1) {
                $kept = substr($sql, 0, $match[0][1] + strlen($match[0][0]));
                $sql = $kept.(preg_match('/\w\z/', $kept) === 1 ? ' ' : '').self::MASK;
            }
        }

        return $sql;
    }

    public static function variable(string $name, ?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        return preg_match(self::VARIABLE, $name) === 1 ? self::MASK : self::cut($value, [self::URL]);
    }
}
