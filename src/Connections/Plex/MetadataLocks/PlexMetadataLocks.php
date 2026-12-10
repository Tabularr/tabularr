<?php

declare(strict_types=1);

namespace App\Connections\Plex\MetadataLocks;

use App\Config\SettingsRegistry;
use App\Connections\Plex\Clients\PlexApiClient;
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

/**
 * Plex's side of the metadata locks. Measured on Plex 1.43.3 on 2026-11-25: no list of items says
 * which fields are locked, so the pages are read, many in one request.
 */
final class PlexMetadataLocks implements MediaServerMetadataLocks
{
    /** Plex's number of each kind of item. */
    private const array TYPES = ['episode' => 4, 'season' => 3, 'show' => 2, 'movie' => 1];

    /** Two languages Plex makes up no title alike in. */
    private const string LANGUAGE = 'en';
    private const string OTHER_LANGUAGE = 'ja';

    public function __construct(
        private readonly PlexApiClient $plex,
    ) {}

    #[Override]
    public function types(): array
    {
        return ['plex'];
    }

    #[Override]
    public function serverId(Connection $connection, string $baseUrl): Result
    {
        $identity = $this->plex->getIdentity($baseUrl, $connection->apiKey);

        return $identity->isFailure() ? self::translate($connection, $identity) : $identity;
    }

    #[Override]
    public function items(Connection $connection, string $baseUrl, array $remoteIds): Result
    {
        $items = [];
        foreach (array_chunk(self::keys($remoteIds), SettingsRegistry::METADATA_LOCK_BATCH_SIZE) as $chunk) {
            $pages = $this->pages($connection, $baseUrl, $chunk);
            if ($pages->isFailure()) {
                return self::translate($connection, $pages);
            }
            foreach ($pages->getValue() as $key => $page) {
                $item = self::item((string) $key, $page);
                if ($item !== null) {
                    $items[(string) $key] = $item;
                }
            }
        }

        return Result::successWithArray($items, '', LogLevel::Debug);
    }

    #[Override]
    public function set(Connection $connection, string $baseUrl, string $libraryId, LockItemKind $kind, array $remoteIds, array $fields, bool $locked): Result
    {
        $keys = self::keys($remoteIds);
        if ($keys === [] || count($keys) !== count($remoteIds) || Cast::toInt($libraryId) < 1) {
            return Result::invalidArgumentFailure('The items to lock do not read.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        foreach (array_chunk($keys, SettingsRegistry::METADATA_LOCK_BATCH_SIZE) as $chunk) {
            $set = $this->plex->putFieldLocks(
                $baseUrl,
                $connection->apiKey,
                $libraryId,
                self::TYPES[$kind->value],
                $chunk,
                array_map(static fn(LockField $field): string => $field->value, $fields),
                $locked,
            );
            if ($set->isFailure()) {
                return self::translate($connection, $set);
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * The pages, with no title where Plex makes one up, such as "Episode 5" for an episode it knows no
     * title of. A lock on one would keep it, so the title Plex learns later would not come. Nothing on
     * the page tells such a title from a real one but the language it is made up in.
     *
     * @param list<int> $keys
     * @return Result<array<int, array<array-key, mixed>>>
     */
    private function pages(Connection $connection, string $baseUrl, array $keys): Result
    {
        $read = $this->plex->getLockPages($baseUrl, $connection->apiKey, $keys, self::LANGUAGE);
        if ($read->isFailure()) {
            return $read;
        }
        $pages = $read->getValue();
        $unsure = array_keys(array_filter($pages, self::mayBeMadeUp(...)));
        if ($unsure === []) {
            return $read;
        }
        $again = $this->plex->getLockPages($baseUrl, $connection->apiKey, $unsure, self::OTHER_LANGUAGE);
        if ($again->isFailure()) {
            return $again;
        }
        foreach ($unsure as $key) {
            if (($again->getValue()[$key]['title'] ?? null) !== ($pages[$key]['title'] ?? null)) {
                $pages[$key]['title'] = '';
            }
        }

        return Result::successWithArray($pages, '', LogLevel::Debug);
    }

    /** @param array<array-key, mixed> $page */
    private static function mayBeMadeUp(array $page): bool
    {
        $number = Cast::toInt($page['index'] ?? 0);

        return in_array(Cast::toString($page['title'] ?? ''), match (Cast::toString($page['type'] ?? '')) {
            LockItemKind::Episode->value => ['Episode ' . $number],
            LockItemKind::Season->value  => $number === 0 ? ['Specials', 'Season 0'] : ['Season ' . $number],
            default                      => [],
        }, true);
    }

    /**
     * @param list<string> $remoteIds
     * @return list<int>
     */
    private static function keys(array $remoteIds): array
    {
        return array_values(array_unique(array_filter(array_map(Cast::toInt(...), $remoteIds), static fn(int $key): bool => $key > 0)));
    }

    /**
     * The item a page shows. Plex knows what an item is when its agent matched it, which gives it a
     * GUID of Plex's own, `plex://`, where an item with no match has a `local://` one.
     *
     * @param array<array-key, mixed> $page
     */
    private static function item(string $remoteId, array $page): ?LockItem
    {
        $kind = LockItemKind::tryFrom(Cast::toString($page['type'] ?? ''));
        if ($kind === null) {
            return null;
        }
        $locked = [];
        foreach (Cast::toList($page['Field'] ?? null) as $field) {
            $field = Cast::toStringKeyedArray($field);
            $name = LockField::tryFrom(Cast::toString($field['name'] ?? ''));
            if ($name !== null && Cast::toBool($field['locked'] ?? false)) {
                $locked[] = $name;
            }
        }
        $paths = [];
        foreach (Cast::toList($page['Media'] ?? null) as $media) {
            foreach (Cast::toList(Cast::toStringKeyedArray($media)['Part'] ?? null) as $part) {
                $path = Cast::toString(Cast::toStringKeyedArray($part)['file'] ?? '');
                if ($path !== '') {
                    $paths[] = $path;
                }
            }
        }

        return new LockItem(
            $remoteId,
            $kind,
            Cast::toString($page['librarySectionID'] ?? ''),
            Cast::toString($page['guid'] ?? ''),
            Cast::toString($page['title'] ?? ''),
            Cast::toString($page['summary'] ?? ''),
            $locked,
            $kind === LockItemKind::Episode ? Cast::toString($page['parentRatingKey'] ?? '') : '',
            match ($kind) {
                LockItemKind::Episode => Cast::toString($page['grandparentRatingKey'] ?? ''),
                LockItemKind::Season  => Cast::toString($page['parentRatingKey'] ?? ''),
                LockItemKind::Show, LockItemKind::Movie => $remoteId,
            },
            $paths,
            Cast::toInt($page['parentIndex'] ?? 0),
            Cast::toInt($page['index'] ?? 0),
            Cast::toInt($page['leafCount'] ?? 0),
            str_starts_with(Cast::toString($page['guid'] ?? ''), 'plex://'),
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
