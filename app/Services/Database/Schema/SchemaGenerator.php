<?php

declare(strict_types=1);

namespace App\Services\Database\Schema;

use App\Data\Database\Schema\ColumnDefinition;
use App\Data\Database\Schema\DefaultValue;
use App\Data\Database\Schema\SchemaLimits;
use App\Data\Database\Schema\SchemaWarning;
use App\Data\Database\Schema\TableDefinition;
use App\Enums\DefaultKind;
use App\Exceptions\Database\SchemaChangeRejectedException;
use Closure;

/**
 * Shared parts of the per-engine DDL generators (Phase 6A): validation, the diff,
 * default clauses and token checks. Each engine's generator owns its SQL.
 *
 * Everything user-supplied reaches SQL in one of three ways only: quoted as an
 * identifier ($quote), escaped as a literal ($literal), or as a token matched against
 * a strict pattern or allowlist (types, default expressions, actions, options).
 */
abstract class SchemaGenerator
{
    /**
     * @param  Closure(string): string  $quote  The driver's identifier quoting.
     * @param  Closure(string): string  $literal  The driver's string literal quoting.
     */
    public function __construct(
        protected readonly Closure $quote,
        protected readonly Closure $literal,
    ) {}

    /**
     * The engine's type grammar (DefinitionValidator::TYPE_BASE, extended).
     */
    abstract protected function typePattern(): string;

    abstract protected function maxIdentifierLength(): int;

    /**
     * @return list<string> Types offered in the designer's dropdown.
     */
    abstract public function types(): array;

    /**
     * @return list<string> Default expressions offered in the designer.
     */
    abstract public function defaultExpressions(): array;

    /**
     * Whether `$expression` (already trimmed) is an allowed default expression; returns
     * its normalized form, or null when it is not allowed.
     */
    abstract protected function normalizeExpression(string $expression): ?string;

    /**
     * Whether a default read from the database is one of the allowed expressions.
     */
    public function isAllowedExpression(string $expression): bool
    {
        return $this->normalizeExpression(trim($expression)) !== null;
    }

    /**
     * @return list<string>
     */
    public function referentialActions(): array
    {
        return ['NO ACTION', 'RESTRICT', 'CASCADE', 'SET NULL', 'SET DEFAULT'];
    }

    public function typeFamily(string $type): string
    {
        return WarningRules::genericFamily($type);
    }

    /**
     * Primary key and auto-increment columns as NOT NULL, whatever the definition says.
     * PostgreSQL refuses NULL on them and MySQL makes them NOT NULL anyway, so a
     * nullable flag there would only yield a failing or never-ending change. (Not for
     * SQLite, where a key column may hold NULL and reads back as nullable.)
     */
    protected function withKeyColumnsNotNull(TableDefinition $desired): TableDefinition
    {
        $columns = array_map(
            static fn (ColumnDefinition $column): ColumnDefinition => $column->nullable && ($column->autoIncrement || in_array($column->name, $desired->primaryKey, true))
                ? new ColumnDefinition(
                    $column->name,
                    $column->originalName,
                    $column->type,
                    false,
                    $column->default,
                    $column->autoIncrement,
                    $column->comment,
                    $column->charset,
                    $column->collation,
                    $column->onUpdate,
                    $column->generationExpression,
                    $column->lockReason,
                )
                : $column,
            $desired->columns,
        );

        return new TableDefinition(
            $desired->table,
            $columns,
            $desired->primaryKey,
            $desired->indexes,
            $desired->foreignKeys,
            $desired->options,
            $desired->primaryKeyName,
            $desired->checkConstraints,
            $desired->originalSql,
        );
    }

    /**
     * Validate the desired definition and diff it against the live one.
     *
     * @throws SchemaChangeRejectedException
     */
    protected function changes(?TableDefinition $current, TableDefinition $desired): TableChanges
    {
        $validator = new DefinitionValidator;
        $validator->validate($desired, new SchemaLimits, $this->maxIdentifierLength(), $this->typePattern());
        $changes = (new TableDiff)->compare($current, $desired);

        foreach ($changes->changedColumns as ['from' => $from, 'to' => $to]) {
            if ($this->normalizeType($from->type) !== $this->normalizeType($to->type)) {
                $validator->checkType($to, $this->typePattern());
            }
        }

        return $changes;
    }

    /**
     * @return list<SchemaWarning>
     */
    protected function warnings(TableChanges $changes): array
    {
        return WarningRules::for($changes, $this->typeFamily(...));
    }

    /**
     * The DEFAULT clause ('' when there is none), with a leading space.
     *
     * @throws SchemaChangeRejectedException
     */
    protected function defaultClause(ColumnDefinition $column): string
    {
        $value = $this->defaultSql($column->name, $column->default);

        return $value === null ? '' : ' DEFAULT '.$value;
    }

    /**
     * The default as SQL, or null for none.
     *
     * @throws SchemaChangeRejectedException
     */
    protected function defaultSql(string $column, DefaultValue $default): ?string
    {
        return match ($default->kind) {
            DefaultKind::None => null,
            DefaultKind::Null => 'NULL',
            DefaultKind::Literal => ($this->literal)((string) $default->value),
            // Read from the database and checked by TableDiff to be unchanged.
            DefaultKind::Preserved => (string) $default->value,
            DefaultKind::Expression => $this->normalizeExpression(trim((string) $default->value))
                ?? throw new SchemaChangeRejectedException(sprintf('Column “%s”: “%s” is not an allowed default expression here.', $column, $default->value), 'invalid_definition'),
        };
    }

    /**
     * Numeric literals, TRUE/FALSE and NULL, shared by every engine's allowlist.
     */
    protected function commonExpression(string $expression): ?string
    {
        return match (true) {
            preg_match('/^-?\d+(\.\d+)?$/', $expression) === 1 => $expression,
            in_array(strtoupper($expression), ['TRUE', 'FALSE', 'NULL'], true) => strtoupper($expression),
            default => null,
        };
    }

    /**
     * ON UPDATE / ON DELETE rule, or '' for none (NO ACTION is every engine's default).
     *
     * @throws SchemaChangeRejectedException
     */
    protected function referentialAction(string $event, ?string $action): string
    {
        if ($action === null || $action === '') {
            return '';
        }

        $normalized = strtoupper((string) preg_replace('/\s+/', ' ', trim($action)));

        if (! in_array($normalized, $this->referentialActions(), true)) {
            throw new SchemaChangeRejectedException(sprintf('“%s” is not a supported %s rule.', $action, $event), 'invalid_definition');
        }

        return $normalized === 'NO ACTION' ? '' : sprintf(' %s %s', $event, $normalized);
    }

    /**
     * A bare word such as a charset, collation or storage engine name.
     *
     * @throws SchemaChangeRejectedException
     */
    protected function token(string $value, string $what): string
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $value) !== 1) {
            throw new SchemaChangeRejectedException(sprintf('“%s” is not a valid %s.', $value, $what), 'invalid_definition');
        }

        return $value;
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    protected function newTableName(string $name, ?string $current = null): string
    {
        if (trim($name) === '' || mb_strlen($name) > $this->maxIdentifierLength()) {
            throw new SchemaChangeRejectedException(sprintf('The new name must have 1 to %d characters.', $this->maxIdentifierLength()), 'invalid_definition');
        }

        if ($current !== null && $name === $current) {
            throw new SchemaChangeRejectedException('The new name is the same as the current one.', 'invalid_definition');
        }

        return $name;
    }

    /**
     * @param  list<string>  $names
     */
    protected function columnList(array $names): string
    {
        return '('.implode(', ', array_map($this->quote, $names)).')';
    }

    protected function normalizeType(string $type): string
    {
        return strtolower((string) preg_replace('/\s+/', '', $type));
    }
}
