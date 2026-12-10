<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\MetadataLocks;

use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MediaServer\MetadataLocks\LockField;
use App\MediaServer\MetadataLocks\LockItem;
use App\MediaServer\MetadataLocks\LockItemKind;
use App\MediaServer\MetadataLocks\MediaServerMetadataLocks;
use Override;
use stdClass;

/**
 * Jellyfin's and Emby's side of the metadata locks. Each item keeps a list of its locked fields,
 * `LockedFields`, in which `Name` is the title and `Overview` the summary, and a lock of the whole
 * item, `LockData`, which holds every field. A listing answers both for many items in one request
 * when its `Fields` name `Settings`, and a lock is set on one item at a time by posting the whole item back with the list changed,
 * through {@see JellyfinFamilyItemEditor}. `LockData` is read and never written, so a lock of the
 * whole item that a person set stays. docs/MEDIA_SERVERS.md "What Jellyfin and Emby do with a lock"
 * has the measurements.
 */
final class JellyfinFamilyMetadataLocks implements MediaServerMetadataLocks
{
    /** The name of each field in `LockedFields`. */
    private const array FIELDS = ['Name' => LockField::Title, 'Overview' => LockField::Summary];

    /** The item types that have locks, as the servers name them. */
    private const array KINDS = ['Episode' => LockItemKind::Episode, 'Season' => LockItemKind::Season, 'Series' => LockItemKind::Show, 'Movie' => LockItemKind::Movie];

    /**
     * What a listing answers of an item beyond what it always answers. `Settings` brings
     * `LockedFields` and `LockData`, which neither server answers for a field of their own name.
     */
    private const string LISTED_FIELDS = 'Path,MediaSources,ProviderIds,Overview,PresentationUniqueKey,RecursiveItemCount,ChildCount,Settings';

    public function __construct(
        private readonly JellyfinFamilyApiClient $api,
        private readonly JellyfinFamilyItemEditor $editor,
    ) {}

    #[Override]
    public function types(): array
    {
        return ['jellyfin', 'emby'];
    }

    #[Override]
    public function serverId(Connection $connection, string $baseUrl): Result
    {
        $id = $this->api->getServerId($baseUrl, $connection->apiKey);

        return $id->isFailure() ? self::translate($connection, $id) : $id;
    }

    #[Override]
    public function items(Connection $connection, string $baseUrl, array $remoteIds): Result
    {
        $ids = self::ids($remoteIds);
        if ($ids === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $user = $this->user($connection, $baseUrl);
        if ($user->isFailure()) {
            return self::translate($connection, $user);
        }
        $items = [];
        foreach (array_chunk($ids, SettingsRegistry::METADATA_LOCK_BATCH_SIZE) as $chunk) {
            $read = $this->editor->items($baseUrl, $connection->apiKey, $user->getValue(), $chunk, self::LISTED_FIELDS);
            if ($read->isFailure()) {
                return self::translate($connection, $read);
            }
            foreach ($read->getValue() as $raw) {
                $item = self::item($raw);
                if ($item !== null && in_array($item->remoteId, $chunk, true)) {
                    $items[$item->remoteId] = $item;
                }
            }
        }

        return Result::successWithArray($items, '', LogLevel::Debug);
    }

    /**
     * Locks or unlocks the fields of each item in a request of its own, so `$libraryId` and `$kind`
     * name nothing the server is told. An item that holds the change already is not posted.
     */
    #[Override]
    public function set(Connection $connection, string $baseUrl, string $libraryId, LockItemKind $kind, array $remoteIds, array $fields, bool $locked): Result
    {
        $ids = self::ids($remoteIds);
        if ($ids === [] || count($ids) !== count($remoteIds)) {
            return Result::invalidArgumentFailure('The items to lock do not read.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $user = $this->user($connection, $baseUrl);
        if ($user->isFailure()) {
            return self::translate($connection, $user);
        }
        $names = array_map(static fn(LockField $field): string => (string) array_search($field, self::FIELDS, true), $fields);
        foreach ($ids as $id) {
            $edited = $this->editor->edit(
                $baseUrl,
                $connection->apiKey,
                $connection->type === 'emby',
                $user->getValue(),
                $id,
                static fn(stdClass $item): bool => self::change($item, $names, $locked),
            );
            if ($edited->isFailure()) {
                return self::translate($connection, $edited);
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * Adds the names to the item's `LockedFields`, or takes them out, and keeps every other entry.
     * A name is matched whatever its case, and written as the server's own list spells it.
     *
     * @param list<string> $names
     */
    private static function change(stdClass $item, array $names, bool $locked): bool
    {
        $before = array_values(array_map(Cast::toString(...), Cast::toList($item->LockedFields ?? [])));
        $has = static fn(string $name): bool => array_any($before, static fn(string $one): bool => strcasecmp($one, $name) === 0);
        $after = $locked
            ? [...$before, ...array_values(array_filter($names, static fn(string $name): bool => !$has($name)))]
            : array_values(array_filter($before, static fn(string $one): bool => !array_any($names, static fn(string $name): bool => strcasecmp($one, $name) === 0)));
        if ($after === $before) {
            return false;
        }
        $item->LockedFields = $after;

        return true;
    }

    /**
     * The administrator a read is made as. Emby answers a whole item only to a user, and a listing
     * made as one carries the counts of a season and a series.
     *
     * @return Result<string>
     */
    private function user(Connection $connection, string $baseUrl): Result
    {
        $user = $this->api->getAdministratorUserId($baseUrl, $connection->apiKey);
        if ($user->isFailure()) {
            return $user;
        }
        $id = Cast::toString($user->getValue());

        return $id === ''
            ? Result::dependencyFailure('The server names no enabled administrator to read items as.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))
            : Result::successWithString($id, '', LogLevel::Debug);
    }

    /**
     * The ids as a list of strings. A numeric id of Emby stays a string, because PHP would turn the
     * key of an array into an integer.
     *
     * @param list<string> $remoteIds
     * @return list<string>
     */
    private static function ids(array $remoteIds): array
    {
        return array_values(array_unique(array_filter(array_map(static fn(string $id): string => trim($id), $remoteIds), static fn(string $id): bool => $id !== '')));
    }

    /**
     * The item a listing answers. A server knows what an episode, a series, or a movie is when it
     * holds an ID of a provider for it, which one with no match has none of. A season counts as
     * known, because Emby on the lab gave no season such an ID, and the lock reaches a season
     * only through an episode of it that is known.
     *
     * @param array<array-key, mixed> $raw
     */
    private static function item(array $raw): ?LockItem
    {
        $kind = self::KINDS[Cast::toString($raw['Type'] ?? '')] ?? null;
        $remoteId = trim(Cast::toString($raw['Id'] ?? ''));
        if ($kind === null || $remoteId === '') {
            return null;
        }
        $locked = [];
        foreach (Cast::toList($raw['LockedFields'] ?? null) as $name) {
            foreach (self::FIELDS as $known => $field) {
                if (strcasecmp(Cast::toString($name), $known) === 0) {
                    $locked[] = $field;
                }
            }
        }
        if (Cast::toBool($raw['LockData'] ?? false)) {
            $locked = array_values(self::FIELDS);
        }
        $paths = [Cast::toString($raw['Path'] ?? '')];
        foreach (Cast::toList($raw['MediaSources'] ?? null) as $source) {
            $paths[] = Cast::toString(Cast::toStringKeyedArray($source)['Path'] ?? '');
        }
        $seriesId = Cast::toString($raw['SeriesId'] ?? '');

        return new LockItem(
            $remoteId,
            $kind,
            '',
            trim(Cast::toString($raw['PresentationUniqueKey'] ?? '')),
            Cast::toString($raw['Name'] ?? ''),
            Cast::toString($raw['Overview'] ?? ''),
            array_values(array_unique($locked, SORT_REGULAR)),
            $kind === LockItemKind::Episode ? Cast::toString($raw['SeasonId'] ?? '') : '',
            match ($kind) {
                LockItemKind::Episode, LockItemKind::Season => $seriesId,
                LockItemKind::Show, LockItemKind::Movie     => $remoteId,
            },
            $kind->isOfAFile() ? array_values(array_unique(array_filter($paths, static fn(string $path): bool => $path !== ''))) : [],
            $kind === LockItemKind::Episode ? Cast::toInt($raw['ParentIndexNumber'] ?? 0) : 0,
            Cast::toInt($raw['IndexNumber'] ?? 0),
            match ($kind) {
                LockItemKind::Show   => Cast::toInt($raw['RecursiveItemCount'] ?? 0),
                LockItemKind::Season => Cast::toInt($raw['ChildCount'] ?? 0),
                default              => 0,
            },
            $kind === LockItemKind::Season || array_any(Cast::toStringKeyedArray($raw['ProviderIds'] ?? null), static fn(mixed $id): bool => trim(Cast::toString($id)) !== ''),
        );
    }

    /**
     * A failed read of the server, in words that name the connection, {@see ConnectionFailure::readFailure()}.
     *
     * @template T
     * @param Result<T> $result
     * @return Result<never>
     */
    private static function translate(Connection $connection, Result $result): Result
    {
        return ConnectionFailure::readFailure($connection, $result, LogCategory::forClass(self::class));
    }
}
