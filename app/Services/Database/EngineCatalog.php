<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Contracts\Database\DatabaseDriverFactory;
use App\Contracts\System\ExtensionInspector;
use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Enums\SslMode;

/**
 * Read model describing every target engine and its real runtime availability,
 * used by the UI to show which engines can be used and which are still planned.
 */
final class EngineCatalog
{
    public function __construct(
        private readonly DatabaseDriverFactory $registry,
        private readonly ExtensionInspector $extensions,
        private readonly bool $sshAvailable = false,
    ) {}

    /**
     * @return list<array{
     *     type: string,
     *     label: string,
     *     defaultPort: int|null,
     *     fileBased: bool,
     *     supportsSchemas: bool,
     *     objectTypes: list<array{type: string, label: string}>,
     *     requiredExtension: string,
     *     extensionLoaded: bool,
     *     driverRegistered: bool,
     *     available: bool,
     *     plannedPhase: int,
     *     sslModes: list<string>,
     *     sslFiles: bool,
     *     queryExport: bool,
     *     ssh: bool,
     *     verified: bool,
     *     closedFeatures: list<string>
     * }>
     */
    public function all(): array
    {
        return array_map($this->describe(...), DatabaseType::cases());
    }

    /**
     * @return array{
     *     type: string,
     *     label: string,
     *     defaultPort: int|null,
     *     fileBased: bool,
     *     supportsSchemas: bool,
     *     objectTypes: list<array{type: string, label: string}>,
     *     requiredExtension: string,
     *     extensionLoaded: bool,
     *     driverRegistered: bool,
     *     available: bool,
     *     plannedPhase: int,
     *     sslModes: list<string>,
     *     sslFiles: bool,
     *     queryExport: bool,
     *     ssh: bool,
     *     verified: bool,
     *     closedFeatures: list<string>
     * }
     */
    public function describe(DatabaseType $type): array
    {
        $extensionLoaded = $this->extensions->isLoaded($type->requiredExtension());
        $driverRegistered = $this->registry->has($type);

        return [
            'type' => $type->value,
            'label' => $type->label(),
            'defaultPort' => $type->defaultPort(),
            'fileBased' => $type->isFileBased(),
            'supportsSchemas' => $type->supportsSchemas(),
            'objectTypes' => array_map(
                static fn (DatabaseObjectType $object): array => ['type' => $object->value, 'label' => $object->pluralLabel()],
                $type->supportedObjectTypes(),
            ),
            'requiredExtension' => $type->requiredExtension(),
            'extensionLoaded' => $extensionLoaded,
            'driverRegistered' => $driverRegistered,
            'available' => $extensionLoaded && $driverRegistered,
            'plannedPhase' => $type->plannedPhase(),
            'sslModes' => array_map(static fn (SslMode $mode): string => $mode->value, $type->sslModes()),
            'sslFiles' => $type->acceptsTlsFiles(),
            'queryExport' => $type->runsReadOnlyQueries() && ! in_array('export', $type->closedFeatures(), true),
            // SSH tunnels: switched on for the deployment, the client found, a network engine.
            'ssh' => $this->sshAvailable && ! $type->isFileBased(),
            'verified' => $type->verifiedOnRealServer(),
            'closedFeatures' => $type->closedFeatures(),
        ];
    }
}
