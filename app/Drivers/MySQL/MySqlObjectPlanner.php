<?php

declare(strict_types=1);

namespace App\Drivers\MySQL;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\SchemaWarning;
use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Enums\MaintenanceAction;
use App\Enums\ObjectAction;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Services\Database\Objects\ObjectPlanner;
use App\Support\Sql\CreateStatementHead;
use App\Support\Sql\CreateStatementParser;
use Closure;

/**
 * MySQL / MariaDB: DDL commits on its own, so a save cannot be rolled back. A view or
 * routine is first created under a temporary name (the engine checks it) and dropped
 * again; only then is the original dropped and the new statement run. When a statement
 * after that DROP fails, the original definition is run again (restore).
 *
 * Triggers get no temporary copy: a second trigger would fire on the table's rows for as
 * long as it exists.
 */
final class MySqlObjectPlanner extends ObjectPlanner
{
    /**
     * @param  Closure(string): string  $quote
     * @param  Closure(string): string  $tempName  Returns __dbstudio_tmp_<16 hex> for a seed.
     */
    public function __construct(Closure $quote, private readonly Closure $tempName)
    {
        parent::__construct($quote);
    }

    /**
     * The same save always gets the same name, so the plan that is applied is the plan
     * that was previewed (the plan hash covers its statements).
     */
    public static function tempName(string $seed): string
    {
        return '__dbstudio_tmp_'.substr(hash('sha256', $seed), 0, 16);
    }

    /**
     * The DEFINER of the current definition when the account may not set it: the object
     * could then not be restored after a failed save. Null when it can be.
     *
     * @param  Closure(?string): bool  $mayUse
     *
     * @throws SchemaChangeRejectedException when the definition cannot be read as a CREATE statement
     */
    public static function unrestorableDefiner(string $currentDefinition, DatabaseType $type, Closure $mayUse): ?string
    {
        $definer = CreateStatementParser::for($type)->parse($currentDefinition)->definer;

        return $mayUse($definer) ? null : $definer;
    }

    public function planSave(?ObjectReference $existing, ?string $currentDefinition, ObjectReference $target, CreateStatementHead $head, ?string $existingIdentityArgs = null): ObjectSavePlan
    {
        $this->assertTarget($existing, $target, $head);
        $this->assertKind($target);

        $plan = $this->createPlan($existing, $target, $head, false);

        if ($plan !== null || $existing === null) {
            return $plan ?? new ObjectSavePlan([$head->statement], [], false, 'create');
        }

        $warnings = [new SchemaWarning('non_atomic', 'MySQL cannot roll back a definition change: the object is dropped and created again. If that fails, the original is restored.', false)];
        $restore = $currentDefinition !== null ? [$currentDefinition] : [];

        if ($existing->kind === DatabaseObjectType::Trigger) {
            return new ObjectSavePlan([$this->drop($existing), $head->statement], $warnings, false, 'drop_create', $restore, 0);
        }

        if ($existing->kind !== DatabaseObjectType::View) {
            $warnings[] = new SchemaWarning('grants_dropped', 'Privileges granted on this routine alone are removed when it is dropped; grant them again after saving.', false);
        }

        $seed = implode("\0", [$existing->database, $existing->kind->value, $existing->name, (string) $currentDefinition, $head->statement]);
        $temporary = $existing->withName(($this->tempName)($seed));

        return new ObjectSavePlan([
            $head->withName($this->qualified($existing->database, $temporary->name)),
            $this->drop($temporary),
            $this->drop($existing),
            $head->statement,
        ], $warnings, false, 'drop_create', $restore, 2, cleanup: [$this->drop($temporary, true)]);
    }

    public function planAction(ObjectReference $object, ObjectAction $action, ?string $newName, ?string $identityArgs = null): SchemaChangePlan
    {
        $this->assertKind($object);

        return match ($action) {
            ObjectAction::Drop => new SchemaChangePlan([$this->drop($object)], [self::dropWarning($object)], false),
            ObjectAction::Rename => $object->kind === DatabaseObjectType::View
                ? new SchemaChangePlan([sprintf('RENAME TABLE %s TO %s', $this->qualified($object->database, $object->name), $this->qualified($object->database, self::newName($newName, $object)))], [], false)
                : throw self::unsupported('MySQL can only rename views; save the routine or trigger under the new name and drop the old one.'),
            ObjectAction::Enable, ObjectAction::Disable => throw self::unsupported('MySQL triggers cannot be enabled or disabled.'),
            ObjectAction::Refresh => throw self::unsupported('MySQL has no materialized views.'),
        };
    }

    public function planMaintenance(TableReference $table, MaintenanceAction $action): SchemaChangePlan
    {
        $qualified = $this->qualified($table->database, $table->name);

        return match ($action) {
            MaintenanceAction::Analyze => new SchemaChangePlan(['ANALYZE TABLE '.$qualified], [], false),
            MaintenanceAction::Optimize => new SchemaChangePlan(['OPTIMIZE TABLE '.$qualified], [], false),
            MaintenanceAction::Vacuum => throw self::unsupported('MySQL has no VACUUM; use Optimize.'),
        };
    }

    /**
     * Whether the connected account may create an object with this DEFINER: itself
     * (CURRENT_USER, or its own user@host), or any account when it holds a privilege
     * that allows naming another definer.
     *
     * @param  string  $currentUser  SELECT CURRENT_USER(): user@host, unquoted.
     * @param  list<string>  $grants  SHOW GRANTS rows.
     * @param  ?string  $mariaDbVersion  Null for MySQL.
     */
    public static function definerAllowed(?string $definer, string $currentUser, array $grants, ?string $mariaDbVersion = null): bool
    {
        if ($definer === null || strtoupper($definer) === 'CURRENT_USER') {
            return true;
        }

        if (self::account($definer) === self::account($currentUser)) {
            return true;
        }

        // MariaDB 10.5 added SET USER; 11.0 took it out of SUPER.
        $allowing = ['ALL PRIVILEGES', 'ALL', ...match (true) {
            $mariaDbVersion === null => ['SUPER', 'SET_USER_ID', 'SET_ANY_DEFINER'],
            version_compare($mariaDbVersion, '10.5.0', '<') => ['SUPER'],
            version_compare($mariaDbVersion, '11.0.0', '<') => ['SUPER', 'SET USER'],
            default => ['SET USER'],
        }];

        foreach ($grants as $grant) {
            if (preg_match('/^GRANT\s+(.+?)\s+ON\s+\*\.\*\s+TO\s/i', $grant, $match) !== 1) {
                continue;
            }

            $privileges = array_map(static fn (string $privilege): string => strtoupper(trim($privilege)), explode(',', $match[1]));

            if (array_intersect($privileges, $allowing) !== []) {
                return true;
            }
        }

        return false;
    }

    protected function locationQualifier(ObjectReference $object): string
    {
        return $object->database;
    }

    /**
     * user@host with quotes removed; host names are case-insensitive, user names are not.
     *
     * @return array{string, string}
     */
    private static function account(string $account): array
    {
        $parts = preg_match('/^(`(?:[^`]|``)*`|\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*"|[^@]*)(?:@(.*))?$/s', trim($account), $match) === 1
            ? [$match[1], $match[2] ?? '%']
            : [$account, '%'];

        return [self::unquote($parts[0]), strtolower(self::unquote($parts[1]))];
    }

    private static function unquote(string $part): string
    {
        $quote = $part[0] ?? '';

        if (in_array($quote, ['`', "'", '"'], true) && strlen($part) >= 2 && str_ends_with($part, $quote)) {
            return str_replace($quote.$quote, $quote, substr($part, 1, -1));
        }

        return $part;
    }

    private function assertKind(ObjectReference $object): void
    {
        if (! in_array($object->kind, [DatabaseObjectType::View, DatabaseObjectType::Procedure, DatabaseObjectType::Function, DatabaseObjectType::Trigger], true)) {
            throw self::unsupported('MySQL has no '.self::label($object->kind).'s.');
        }
    }

    private function qualified(?string $database, string $name): string
    {
        return ($database !== null && $database !== '' ? ($this->quote)($database).'.' : '').($this->quote)($name);
    }

    private function drop(ObjectReference $object, bool $ifExists = false): string
    {
        return sprintf('DROP %s %s%s', strtoupper($object->kind->value), $ifExists ? 'IF EXISTS ' : '', $this->qualified($object->database, $object->name));
    }
}
