<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\AppVersion;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * A permission of a connection: something Tabularr may change in the connected service.
 *
 * Each is off until a person turns it on. A task a person runs is what makes the change, and
 * reading needs none of them.
 */
enum ConnectionChange: string
{
    case WatchHistory = 'watch_history';
    case EpisodeOrders = 'episode_orders';
    case LibraryAgents = 'library_agents';
    case MetadataLocks = 'metadata_locks';
    case FileQualities = 'file_qualities';
    case ReleaseProfiles = 'release_profiles';

    /** The permission's name, which starts with Allow so that it reads as a permission and not as an action. */
    public function label(): string
    {
        return match ($this) {
            self::WatchHistory => 'Allow Writing Watch History',
            self::EpisodeOrders => 'Allow Setting Episode Orders',
            self::LibraryAgents => 'Allow Changing Library Agents',
            self::MetadataLocks => 'Allow Locking Metadata',
            self::FileQualities => 'Allow Changing File Qualities',
            self::ReleaseProfiles => 'Allow Adding Release Profiles',
        };
    }

    /** The heading the permissions of a connection type stand under in its dialog. */
    public static function heading(string $type): string
    {
        return ConnectionTypeCatalog::label($type) . ' Permissions';
    }

    /** Why a change through the connection is refused while this permission is off, and where it is turned on. */
    public function isOffIn(Connection $connection): string
    {
        return $this->offIn($connection) . '. ' . $this->turnOnIn($connection);
    }

    /** The clause that says this permission is off in the connection, such as "Allow Changing File Qualities is off in Tabularr's Sonarr connection". */
    public function offIn(Connection $connection): string
    {
        return sprintf("%s is off in %s's %s connection", NameMark::of($this->label()), AppVersion::NAME, $connection->name);
    }

    /**
     * The sentence that says where this permission is turned on: in the dialog of the connection,
     * which a person finds by the name they gave it on the Connections page, such as "Open Lab
     * Sonarr on the Connections page of Settings, and turn on Allow Changing File Qualities under
     * Sonarr Permissions."
     */
    public function turnOnIn(Connection $connection): string
    {
        return sprintf(NameMark::fromStars('Open %s on the %s page of *Settings*, and turn on %s under %s.'), $connection->name, NameMark::of(SettingsPath::Connections->page()), NameMark::of($this->label()), NameMark::of(self::heading($connection->type)));
    }

    /** The name of the dialog's switch. */
    public function field(): string
    {
        return 'allow_' . $this->value;
    }

    /**
     * The changes a row from outside may make, by value: those the connection of its id permits here
     * now. A file or a backup grants none, and takes none away. What was said of a server is not said
     * of another, so a connection that is not here, and one the row gives another type or address, permits none.
     *
     * @param Connection|null $known the connection this installation has under the row's id
     * @param array<string, mixed> $row
     * @return list<string>
     */
    public static function keptBy(?Connection $known, array $row): array
    {
        $same = $known !== null
            && $known->type === strtolower(trim(Cast::toString($row['type'] ?? '')))
            && ConnectionTarget::of($known->toArray()) === ConnectionTarget::of($row);

        return $same ? array_map(static fn(self $change): string => $change->value, $known->allowedChanges) : [];
    }

    /**
     * The changes a stored list permits. A value no case has, or one the type does not offer, is left out.
     *
     * @return list<self>
     */
    public static function listFrom(mixed $stored, string $type): array
    {
        $values = array_map(Cast::toString(...), Cast::toList($stored));

        return array_values(array_filter(
            ConnectionTypeCatalog::changesOf($type),
            static fn(self $change): bool => in_array($change->value, $values, true),
        ));
    }
}
