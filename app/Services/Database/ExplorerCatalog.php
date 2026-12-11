<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Data\Database\Metadata\TableReference;
use App\Enums\DatabaseObjectType;
use App\Exceptions\Database\DatabaseDriverException;
use App\Http\Presenters\MetadataPresenter;
use App\Models\ConnectionProfile;
use App\Models\User;

/**
 * What the database explorer shows, as presented arrays, through the metadata cache.
 *
 * Every list has one cache key, so the explorer tree, the object tabs and the object
 * search share entries: searching a database warms the tree and the reverse. Callers
 * must have authorized the user for the profile and checked that it is connected
 * (DatabaseMetadataService::ensureConnected) before calling.
 */
final class ExplorerCatalog
{
    /** Most results one search returns. */
    public const SEARCH_LIMIT = 200;

    /** Most schemas one search reads (each costs up to three catalogue queries once). */
    public const SEARCH_SCHEMA_LIMIT = 100;

    public function __construct(
        private readonly DatabaseMetadataService $metadata,
        private readonly MetadataCache $cache,
        private readonly MetadataPresenter $presenter,
    ) {}

    /**
     * @return list<array<string, mixed>>
     *
     * @throws DatabaseDriverException
     */
    public function databases(User $user, ConnectionProfile $profile, bool $refresh = false): array
    {
        /** @var list<array<string, mixed>> */
        return $this->cache->remember($user->id, $profile, ['databases'], $refresh, fn (): array => $this->presenter->databases(
            $this->metadata->databases($user, $profile),
        ));
    }

    /**
     * Empty, without a query, for engines without schemas.
     *
     * @return list<array<string, mixed>>
     *
     * @throws DatabaseDriverException
     */
    public function schemas(User $user, ConnectionProfile $profile, string $database, bool $refresh = false): array
    {
        if (! $profile->type->supportsSchemas()) {
            return [];
        }

        /** @var list<array<string, mixed>> */
        return $this->cache->remember($user->id, $profile, ['schemas', $database], $refresh, fn (): array => $this->presenter->schemas(
            $this->metadata->schemas($user, $profile, $database),
        ));
    }

    /**
     * Tables, views and materialized views.
     *
     * @return list<array<string, mixed>>
     *
     * @throws DatabaseDriverException
     */
    public function objects(User $user, ConnectionProfile $profile, string $database, ?string $schema, bool $refresh = false): array
    {
        $schema = $this->schemaFor($profile, $schema);

        /** @var list<array<string, mixed>> */
        return $this->cache->remember($user->id, $profile, ['objects', $database, $schema], $refresh, fn (): array => $this->presenter->objects(
            $this->metadata->tables($user, $profile, $database, $schema),
        ));
    }

    /**
     * Procedures and functions. Empty, without a query, for engines without them.
     *
     * @return list<array<string, mixed>>
     *
     * @throws DatabaseDriverException
     */
    public function routines(User $user, ConnectionProfile $profile, string $database, ?string $schema, bool $refresh = false): array
    {
        if (! $this->lists($profile, DatabaseObjectType::Procedure) && ! $this->lists($profile, DatabaseObjectType::Function)) {
            return [];
        }

        $schema = $this->schemaFor($profile, $schema);

        /** @var list<array<string, mixed>> */
        return $this->cache->remember($user->id, $profile, ['routines', $database, $schema], $refresh, fn (): array => $this->presenter->routines(
            $this->metadata->routines($user, $profile, $database, $schema),
        ));
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws DatabaseDriverException
     */
    public function triggers(User $user, ConnectionProfile $profile, string $database, ?string $schema, bool $refresh = false): array
    {
        if (! $this->lists($profile, DatabaseObjectType::Trigger)) {
            return [];
        }

        $schema = $this->schemaFor($profile, $schema);

        /** @var list<array<string, mixed>> */
        return $this->cache->remember($user->id, $profile, ['triggers', $database, $schema], $refresh, fn (): array => $this->presenter->triggers(
            $this->metadata->triggers($user, $profile, $database, $schema),
        ));
    }

    /**
     * Columns, indexes and outgoing foreign keys; null when the object has no readable
     * columns (it does not exist, or the account may not see it).
     *
     * @return array<string, mixed>|null
     *
     * @throws DatabaseDriverException
     */
    public function structure(User $user, ConnectionProfile $profile, TableReference $table, bool $refresh = false): ?array
    {
        $table = new TableReference($table->name, $this->schemaFor($profile, $table->schema), $table->database);
        $key = ['structure', $table->database, $table->schema, $table->name];

        $data = $this->cache->remember($user->id, $profile, $key, $refresh, function () use ($user, $profile, $table): array {
            $columns = $this->metadata->columns($user, $profile, $table);

            if ($columns === []) {
                return ['missing' => true];
            }

            return $this->presenter->structure(
                $columns,
                $this->metadata->indexes($user, $profile, $table),
                $this->metadata->foreignKeys($user, $profile, $table),
            );
        });

        return ($data['missing'] ?? false) === true ? null : $data;
    }

    /**
     * A routine's or trigger's CREATE statement. Null when the object does not exist;
     * `definition` is null when it exists but the account may not read its body.
     *
     * @param  DatabaseObjectType  $type  Procedure, Function or Trigger.
     * @param  string  $name  Routines: their specificName; triggers: their name.
     * @param  string|null  $table  Triggers: the table they belong to.
     * @return array{definition: string|null}|null
     *
     * @throws DatabaseDriverException
     */
    public function definition(
        User $user,
        ConnectionProfile $profile,
        string $database,
        ?string $schema,
        DatabaseObjectType $type,
        string $name,
        ?string $table,
        bool $refresh = false,
    ): ?array {
        if (! $this->lists($profile, $type)) {
            return null;
        }

        $schema = $this->schemaFor($profile, $schema);
        $key = ['definition', $database, $schema, $type->value, $table, $name];

        $data = $this->cache->remember($user->id, $profile, $key, $refresh, function () use ($user, $profile, $database, $schema, $type, $name, $table): array {
            $definition = $type === DatabaseObjectType::Trigger
                ? $this->metadata->triggerDefinition($user, $profile, $database, $schema, (string) $table, $name)
                : $this->metadata->routineDefinition($user, $profile, $database, $schema, $type, $name);

            return $definition === null ? ['missing' => true] : ['definition' => $definition === '' ? null : $definition];
        });

        if (($data['missing'] ?? false) === true) {
            return null;
        }

        return ['definition' => is_string($data['definition'] ?? null) ? $data['definition'] : null];
    }

    /**
     * Objects of one database whose name contains $query (case-insensitive), across its
     * non-system schemas. Reads the same cached lists as the tree, so it loads nothing
     * the tree would not, and at most once per cache lifetime.
     *
     * @return array{results: list<array<string, mixed>>, truncated: bool}
     *
     * @throws DatabaseDriverException
     */
    public function search(User $user, ConnectionProfile $profile, string $database, string $query): array
    {
        $needle = mb_strtolower($query);
        $matches = static fn (mixed $name): bool => is_string($name) && str_contains(mb_strtolower($name), $needle);

        $schemas = [null];
        $truncated = false;

        if ($profile->type->supportsSchemas()) {
            $names = array_values(array_map(
                static fn (array $schema): string => (string) $schema['name'],
                array_filter($this->schemas($user, $profile, $database), static fn (array $schema): bool => ($schema['isSystem'] ?? false) !== true),
            ));
            $truncated = count($names) > self::SEARCH_SCHEMA_LIMIT;
            $schemas = array_slice($names, 0, self::SEARCH_SCHEMA_LIMIT);
        }

        $results = [];

        foreach ($schemas as $schema) {
            foreach ($this->objects($user, $profile, $database, $schema) as $object) {
                if ($matches($object['name'])) {
                    $results[] = ['type' => $object['kind'], 'name' => $object['name'], 'schema' => $schema, 'table' => null, 'specificName' => null, 'detail' => null];
                }
            }

            foreach ($this->routines($user, $profile, $database, $schema) as $routine) {
                if ($matches($routine['name'])) {
                    $results[] = ['type' => $routine['kind'], 'name' => $routine['name'], 'schema' => $schema, 'table' => null, 'specificName' => $routine['specificName'], 'detail' => $routine['arguments']];
                }
            }

            foreach ($this->triggers($user, $profile, $database, $schema) as $trigger) {
                if ($matches($trigger['name'])) {
                    $results[] = ['type' => 'trigger', 'name' => $trigger['name'], 'schema' => $schema, 'table' => $trigger['table'], 'specificName' => null, 'detail' => $trigger['table']];
                }
            }

            if (count($results) > self::SEARCH_LIMIT) {
                break;
            }
        }

        if (count($results) > self::SEARCH_LIMIT) {
            $truncated = true;
            $results = array_slice($results, 0, self::SEARCH_LIMIT);
        }

        return ['results' => $results, 'truncated' => $truncated];
    }

    /** The schema to use: ignored by engines without schemas. */
    private function schemaFor(ConnectionProfile $profile, ?string $schema): ?string
    {
        return $profile->type->supportsSchemas() ? $schema : null;
    }

    private function lists(ConnectionProfile $profile, DatabaseObjectType $type): bool
    {
        return in_array($type, $profile->type->explorerObjectTypes(), true);
    }
}
