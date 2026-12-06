<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;

/**
 * Read model describing every target engine and its real runtime availability,
 * used by the UI to show which engines can be used and which are still planned.
 */
final class EngineCatalog
{
    /**
     * @param  \Closure(string): bool|null  $extensionLoaded  Injectable for tests.
     */
    public function __construct(
        private readonly DriverRegistry $registry,
        private readonly ?\Closure $extensionLoaded = null,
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
     *     plannedPhase: int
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
     *     plannedPhase: int
     * }
     */
    public function describe(DatabaseType $type): array
    {
        $extensionLoaded = $this->isExtensionLoaded($type->requiredExtension());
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
        ];
    }

    private function isExtensionLoaded(string $extension): bool
    {
        return $this->extensionLoaded !== null
            ? ($this->extensionLoaded)($extension)
            : extension_loaded($extension);
    }
}
