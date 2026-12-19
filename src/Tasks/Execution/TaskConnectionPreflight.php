<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionNeed;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\MissingApiKeyText;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Tasks\Execution\Models\TaskDefinition;

/**
 * The connections a task needs, answered from the usable ones: the service names Run Task labels
 * it with, and the refusal of a task with none connected.
 *
 * Every launch door asks the refusal before a job exists, as it asks {@see TaskToolPreflight}:
 * {@see TaskHandler::launch()} for the app and the API, and {@see \App\Tasks\Cli\CliTaskRunner}
 * for `bin/run.php`. Only a task that declares `requiredConnections` is gated. Whether a task's
 * need is met is {@see ProviderAvailability::meets()}' answer, which a schedule of the task reads too.
 */
final readonly class TaskConnectionPreflight
{
    /** What the reader does first under Settings → Connections, for each of the two refusals. */
    public const string FIX_ADD = 'Add one';
    public const string FIX_KEY = 'Enter the key';

    public const string FIX_HINT = self::FIX_ADD . self::FIX_PLACE;

    private const string FIX_PLACE = ' under ' . NameMark::OPEN . SettingsPath::Connections->value . NameMark::CLOSE . '.';

    public function __construct(
        private ProviderAvailability $providerAvailability,
    ) {}

    /**
     * Whether any of the connection types has a usable connection, which a choice of a task's
     * option that names a source asks before Run Task offers it. {@see ProviderAvailability::meets()}
     * answers it, as it answers whether the task itself can run.
     *
     * @param list<string> $types
     */
    public function anyConnected(array $types): bool
    {
        return $this->providerAvailability->meets(ConnectionNeed::anyOfTypes($types));
    }

    /**
     * The task's need as {@see ProviderAvailability::meets()} answers it: each role it requires, narrowed to the
     * types that serve the task, and met by any of them when the task accepts any role.
     */
    public static function needOf(TaskDefinition $definition): ConnectionNeed
    {
        $roles = $definition->getRequiredConnections();

        return ConnectionNeed::ofTypes(
            $roles,
            array_map(static fn(ConnectionRole $role): array => self::servingTypes($definition, $role), $roles),
            $definition->acceptsAnyRequiredConnection(),
        );
    }

    /**
     * The connected services that serve this task, in the catalog's order, each as its type,
     * such as "sonarr", which also names its color token, and its name, such as "Sonarr".
     * Empty when the task needs no connection or none is connected.
     *
     * @return list<array{type: string, label: string}>
     */
    public function connectedServices(TaskDefinition $definition): array
    {
        $services = [];
        foreach ($definition->getRequiredConnections() as $role) {
            foreach (self::servingTypes($definition, $role) as $type) {
                if ($this->providerAvailability->hasConnectionType($type)) {
                    $services[$type] = ['type' => $type, 'label' => self::label($type)];
                }
            }
        }

        return array_values($services);
    }

    /**
     * Why this task cannot run, as in "No Sonarr or Radarr is connected", or null when each
     * role it needs has a usable connection, or any role of a task that accepts any. An enabled
     * connection that only lacks its API key is named instead. Run Task shows it on the task's
     * tile.
     */
    public function missing(TaskDefinition $definition): ?string
    {
        $types = $this->unservedTypes($definition);
        if ($types === []) {
            return null;
        }
        $keyless = MissingApiKeyText::clause($this->providerAvailability->keylessConnections($types));

        return $keyless !== ''
            ? ucfirst($keyless)
            : 'No ' . ListWords::joined(array_map(self::label(...), $types), 'or') . ' is connected';
    }

    /** How the refused task's reader starts, as in "Add one", under Settings → Connections. */
    public function fix(TaskDefinition $definition): string
    {
        return $this->providerAvailability->keylessConnections($this->unservedTypes($definition)) === [] ? self::FIX_ADD : self::FIX_KEY;
    }

    /**
     * For each role the task needs, the names of the services that could serve it, connected or
     * not, as the website's task pages list them. A task that accepts any role has one group.
     *
     * @return list<list<string>>
     */
    public static function servingLabels(TaskDefinition $definition): array
    {
        return array_map(
            static fn(array $types): array => array_map(self::label(...), $types),
            self::servingTypeGroups($definition),
        );
    }

    /** The sentence every launch door refuses this task with, or null when it can run. */
    public function refusal(TaskDefinition $definition): ?string
    {
        $missing = $this->missing($definition);

        return $missing === null
            ? null
            : sprintf('%s cannot run: %s. %s%s', $definition->getLabel(), lcfirst($missing), $this->fix($definition), self::FIX_PLACE);
    }

    /**
     * The types of the first need no usable connection serves, or an empty list when every need
     * is served.
     *
     * @return list<string>
     */
    private function unservedTypes(TaskDefinition $definition): array
    {
        return $this->providerAvailability->unservedTypes(self::needOf($definition));
    }

    /**
     * The connection types that can serve each need of the task. One type of each group must
     * be connected.
     *
     * @return list<list<string>>
     */
    private static function servingTypeGroups(TaskDefinition $definition): array
    {
        return self::needOf($definition)->typeGroups();
    }

    /**
     * The connection types that can serve this task in `$role`. A media manager is narrowed by
     * the task's media kinds, and a per-server task to its own server type.
     *
     * @return list<string>
     */
    private static function servingTypes(TaskDefinition $definition, ConnectionRole $role): array
    {
        $serverType = $definition->getMediaServerType();
        if ($role === ConnectionRole::MediaServer && $serverType !== null) {
            return [$serverType];
        }
        $providerType = $definition->getProviderType();
        if ($role === ConnectionRole::MetadataProvider && $providerType !== null) {
            return [$providerType];
        }
        $kinds = $definition->getConnectionKinds();
        if ($role !== ConnectionRole::MediaManager || $kinds === []) {
            return $role->types();
        }

        return array_values(array_filter(
            $role->types(),
            static fn(string $type): bool => in_array(ConnectionTypes::find($type)?->libraryKind, $kinds, true),
        ));
    }

    private static function label(string $type): string
    {
        return ConnectionTypes::find($type)->label ?? $type;
    }
}
