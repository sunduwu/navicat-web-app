# Phase 8B — CockroachDB and SSH tunnels

Phase 8B adds CockroachDB as a full engine (connections, SQL editor, explorer, data tab, table designer, views, routines and triggers, maintenance, export and import), and SSH tunnels for every network engine: a connection can reach its database through an SSH server, with the server's host key pinned per connection. Oracle is Phase 8C.

## SSH tunnels

The app starts the OpenSSH client (`ssh -N -L`) for a connection that has SSH turned on, forwards a free local port to the database host and port as the SSH server sees them, and connects the driver to that local port. The client is started with an argument list (never a shell), an empty config file (`-F`), and only the options it needs: no agent, no jump hosts, no remote commands, no other forwarding.

### Settings

| Variable | Default | Meaning |
|---|---|---|
| `DB_CONNECTIONS_SSH_ENABLED` | `true` | Offer SSH in the connection dialog. |
| `DB_CONNECTIONS_SSH_BINARY` | `C:\Windows\System32\OpenSSH\ssh.exe` on Windows, else `/usr/bin/ssh` | The OpenSSH client, by absolute path. If it is missing, the dialog does not offer SSH. |
| `DB_CONNECTIONS_SSH_ALLOWED_PORTS` | 22 plus `DB_CONNECTIONS_ALLOWED_PORTS` | Ports an SSH server may use. |
| `DB_CONNECTIONS_SSH_START_TIMEOUT` | `15` | Seconds a tunnel may take to come up (handshake and login). |
| `DB_CONNECTIONS_SSH_PHP` | this PHP, or the `php` beside it | The PHP CLI that answers the client's password and passphrase prompts (`resources/ssh/askpass`). |

The SSH host follows the same network rules as a database host (`DB_CONNECTIONS_ALLOWED_HOSTS`, the blocked ranges, the metadata endpoints). Managing SSH settings needs the manage-connections permission, like the rest of a connection.

### In the connection dialog

1. Turn on **SSH tunnel** and fill in the SSH host, port and user.
2. Choose **Password** or **Private key**. A key file (OpenSSH or PEM, at most 16 KB) is read in the browser and sent once; a key with a passphrase needs the passphrase.
3. Click **Test**. The first test shows the server's host key (algorithm and SHA256 fingerprint) and connects nothing. Check the fingerprint with the server's administrator, then click **Trust this key**: the test runs again with that key pinned.
4. Save. The key is stored with the connection. If the SSH host or port changes, the key is cleared and must be trusted again. **Forget key** clears it at once.

Passwords, private keys and passphrases are encrypted in `connection_profiles` like the database password. They are never sent back to the browser, written to logs, passed on a command line or put in the jobs table: the client gets them through the askpass helper and a private temporary folder, which is deleted when the tunnel closes.

### TLS through a tunnel

The driver connects to `127.0.0.1` on the tunnel's local port, so a certificate check against the database host name needs the driver to send that name:

| Engine | Through a tunnel |
|---|---|
| PostgreSQL, CockroachDB | every mode, verify_full included (the host name goes to libpq as the TLS server name) |
| MySQL, MariaDB | up to verify_ca; verify_full is refused with a message |
| SQL Server | require; verify_full is refused with a message |

### Testing SSH

The SSH integration tests read `DB_IT_SSH_HOST`, `DB_IT_SSH_PORT`, `DB_IT_SSH_USERNAME`, and for each kind of login `DB_IT_SSH_PASSWORD`, `DB_IT_SSH_KEY` (a key file without a passphrase), `DB_IT_SSH_KEY_ENCRYPTED` and `DB_IT_SSH_KEY_PASSPHRASE` from `.env.testing` (gitignored). A test whose setting is missing is skipped with a message.

To test password logins on Windows, install OpenSSH Server and a local account that can only forward to the test databases. In an elevated PowerShell:

```powershell
Add-WindowsCapability -Online -Name OpenSSH.Server~~~~0.0.1.0
```

```powershell
$password = Read-Host -AsSecureString "Password for dbstudio_ssh"
```

```powershell
New-LocalUser -Name dbstudio_ssh -Password $password -PasswordNeverExpires -UserMayNotChangePassword
```

Then add to the end of `C:\ProgramData\ssh\sshd_config`:

```text
Match User dbstudio_ssh
    AllowTcpForwarding local
    PermitOpen localhost:5432 localhost:26257 127.0.0.1:5432 127.0.0.1:26257
    X11Forwarding no
    AllowAgentForwarding no
    PermitTTY no
    ForceCommand cmd.exe /c exit
```

```powershell
Start-Service sshd
```

Put the same password in `DB_IT_SSH_PASSWORD` in `.env.testing` yourself. Test keys are made in a folder outside the repository, never with a passphrase you use elsewhere:

```powershell
ssh-keygen -t ed25519 -N '""' -f C:\dbstudio-ssh\client_plain
```

```powershell
ssh-keygen -t ed25519 -N 'test-only-passphrase' -f C:\dbstudio-ssh\client_enc
```

Add both `.pub` files to the account's `authorized_keys`, and point `DB_IT_SSH_KEY` and `DB_IT_SSH_KEY_ENCRYPTED` at the private files. Remove the account and stop the service when testing is done.

## CockroachDB

CockroachDB is reached through `pdo_pgsql`. It is a separate engine in the dialog: a PostgreSQL connection that reaches a CockroachDB server is refused with a message telling the user to choose CockroachDB.

- **Version.** v24.1 or later; older versions are refused at connect with the version found.
- **Database.** CockroachDB accepts a connection to a database that does not exist; the app checks and refuses it.
- **TLS.** Every mode, with a CA, a client certificate and a key, as on PostgreSQL. prefer tries TLS and falls back to plain only when the server does not do TLS (an insecure node).
- **Read-only SQL.** CockroachDB commits a read-only transaction before DDL by default, which would let DDL through. Read-only statements and export snapshots run with `SET LOCAL autocommit_before_ddl = off`, so every change is refused.
- **Stop.** A running query is cancelled with `CANCEL QUERY` on the session's own queries. A SELECT the editor runs through a cursor is not interrupted (CockroachDB runs the cursor's query to its first row and cannot cancel it); it ends at the query timeout. Stop reports that.
- **Hidden rowid.** A table without a primary key has CockroachDB's hidden `rowid` key. The data tab reads it to edit rows but does not show it; the designer, SQL files and the column list leave it out.
- **Big integers.** `unique_rowid()` values (around 1.2e18) are carried as strings everywhere past 2^53, so edits and exports keep every digit.

### Table designer

CockroachDB cannot roll back schema changes: tables are schema-locked in explicit transactions, and a changed column type runs as a background job. A designer plan runs statement by statement, and the SQL preview says so.

- A failed plan keeps the statements that ran before it; the result lists them.
- A column type change runs on its own: a plan with a type change and any other change is refused with a message.
- The primary key changes with `ALTER PRIMARY KEY`, which keeps the old key as a unique index (the preview warns). A primary key cannot be removed, only replaced.
- Text defaults with quotes are read from CockroachDB's `e'…'` form, so they come back unchanged.

### Views, routines and triggers

- Views and routines are saved in one transaction.
- Triggers and materialized views are saved statement by statement: CockroachDB creates and drops triggers only outside a transaction, and a materialized view created in a transaction is not visible until it commits. If the new definition fails after the old one was dropped, the old one is created again.
- A trigger's enabled or disabled state is kept when it is saved.
- A trigger function that a trigger uses cannot be changed (CockroachDB refuses it). The save says which triggers use it: drop the trigger, save the function, then create the trigger again.
- Maintenance offers Analyze only.

### Export and import

- Exports read a snapshot `AS OF SYSTEM TIME '-1us'`, which is never restarted by later writes.
- SQL files put the primary key in `CREATE TABLE` and keep `unique_rowid()` defaults and identity sequences.
- A 40001 retry error fails an import: "CockroachDB asked to retry the import's transaction, so no row was kept: …". Nothing is kept, and the import can be run again.

### Testing CockroachDB

Tests read `DB_IT_COCKROACH_HOST/PORT/USERNAME/PASSWORD` (a secure node, reached with `sslmode=require`) and `DB_IT_TLS_COCKROACH_*` with `DB_IT_TLS_DIR` for the certificate tests. The login needs `CREATEDB`, and the tests create and drop only `dbstudio_it_*` databases. A throwaway single node with test certificates, from the CockroachDB release folder:

```powershell
cockroach cert create-ca --certs-dir=C:\dbstudio-crdb\certs --ca-key=C:\dbstudio-crdb\ca.key
```

```powershell
cockroach cert create-node localhost 127.0.0.1 --certs-dir=C:\dbstudio-crdb\certs --ca-key=C:\dbstudio-crdb\ca.key --lifetime=8760h
```

```powershell
cockroach cert create-client root --certs-dir=C:\dbstudio-crdb\certs --ca-key=C:\dbstudio-crdb\ca.key
```

```powershell
cockroach start-single-node --certs-dir=C:\dbstudio-crdb\certs --listen-addr=127.0.0.1:26257 --http-addr=127.0.0.1:8090 --store=path=C:\dbstudio-crdb\data,size=6GiB
```

Then create the test login with a password (as root, with `cockroach sql --certs-dir=…`): `CREATE USER dbstudio_it WITH PASSWORD '…' CREATEDB;`. For the TLS tests, sign the node certificate with the CA from `scripts/tls/make-test-certificates.php` instead.

A node with less than 5% free disk pauses backfills, and schema changes then wait past the query timeout. Give the store a size limit and free disk space.

```powershell
php -d extension=pdo_pgsql -d extension=zip vendor/bin/phpunit --testsuite Integration --filter CockroachDbDriverTest
```

Each test creates its own database, so the class takes about 15 minutes; run it in the background.

## Known limits

- **SSH.**
  - Each request opens its own tunnel (one SSH handshake per request); a tunnel is shared by the requests that overlap.
  - No jump hosts, SSH agent or keyboard-interactive login.
  - verify_full through a tunnel works only on PostgreSQL and CockroachDB.
  - The database host name is resolved by the SSH server, not by the app.
  - Password and passphrase logins depend on the askpass helper. Passphrase logins were proven with Windows `ssh.exe` 9.5; password logins need an account on a real SSH server (`DB_IT_SSH_PASSWORD`) and were not run here. On Linux, `resources/ssh/askpass` must be executable: it is committed with mode 755, and the app sets the mode itself if a copy lost it. Not yet run on Linux.
- **CockroachDB.**
  - Designer plans are not atomic, and a column type change runs on its own.
  - No Vacuum or Optimize.
  - No row estimates or table sizes: CockroachDB does not report them to a non-admin login.
  - A running cursor (the SELECT in the editor) is not cancelled by Stop; it ends at the query timeout.
  - A hidden `rowid` that is the last column of a SELECT written in the editor is dropped by the cursor; such rows cannot be edited from the editor's result (the data tab works).
  - A DDL statement can wait past the timeout on a paused schema job (low disk, a failed earlier change).
  - A trigger function in use cannot be changed until its triggers are dropped.
  - An export must finish within the garbage-collection window (`gc.ttlseconds`, 4 hours by default).
  - 40001 retry errors are shown, not retried.
  - NOT VISIBLE columns other than `rowid` come back visible from a SQL file.
  - v24.1 or later.
- **MySQL 8** is still not verified: no MySQL 8 server is available for the tests.
