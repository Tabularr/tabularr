<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Config\Model\MediaKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaItemKind;

/**
 * The other files of what a file holds, for its History: each episode or track its line of versions
 * is linked to now or was linked to before, its film, or its extra, with every file of another line
 * linked to it now or before. An episode is one identity however many files hold it, so a file of
 * three episodes lists the other files of each, and a file split into parts lists the file it was
 * cut from. See docs/MEDIA_IDENTITY.md "History by identity".
 */
final class FileHistoryIdentities
{
    /** The line a version of the file itself belongs to. */
    public const string OWN_LINE = 'own';

    /** An episode of a series, which a file links through `media_entry_items`. */
    public const string EPISODE = 'episode';

    /** A track of an album, which a file links through `media_entry_items`. */
    public const string TRACK = 'track';

    /** A film, which every file of a movie's own items holds, whatever its part. */
    public const string FILM = 'film';

    /** A film's extra, which the items of one key of a title hold. */
    public const string EXTRA = 'extra';

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The identities the files `$ownIds` hold, in the order of the file's episodes, then the
     * episodes it was on before, then its film or extra, each with the files of the other lines.
     *
     * @param list<int> $ownIds The file's own versions.
     * @return Result<list<array{key: string, kind: string, volume: int|null, number: int|null, held_before: bool, file_ids: list<int>}>>
     */
    public function otherFilesOf(array $ownIds): Result
    {
        if ($ownIds === []) {
            return Result::successWithArray([]);
        }
        $own = SqlBoundValues::of($ownIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $items = $this->runner->fetchAll(
            'SELECT DISTINCT mi.id, mi.kind, mi.media_title_id, mi.extra_key, mt.kind AS title_kind
               FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id LEFT JOIN media_titles mt ON mt.id = mi.media_title_id
              WHERE mf.id IN (' . $own->sql . ')',
            $own->bindings,
            'FileHistoryIdentities items',
            LogCategory::forClass(self::class),
        );
        if ($items->isFailure()) {
            return $items;
        }
        $ownItems = [];
        $films = [];
        $extras = [];
        foreach ($items->getValue() as $row) {
            $itemId = RowCast::int($row['id'] ?? null);
            $ownItems[] = $itemId;
            $kind = RowCast::string($row['kind'] ?? '');
            $titleId = RowCast::int($row['media_title_id'] ?? null);
            if ($kind === MediaItemKind::TITLE && RowCast::string($row['title_kind'] ?? '') === MediaKind::Movie->titleKind()) {
                $films[$titleId] = true;
            } elseif ($kind === MediaItemKind::EXTRA) {
                $extras[$titleId . "\0" . RowCast::string($row['extra_key'] ?? '')] = [$titleId, RowCast::string($row['extra_key'] ?? '')];
            }
        }
        if ($ownItems === []) {
            return Result::successWithArray([]);
        }

        $entries = $this->entriesOf($ownItems);
        if ($entries->isFailure()) {
            return $entries;
        }
        $identities = $entries->getValue();
        foreach (array_keys($films) as $titleId) {
            $identities[] = ['key' => 'film:' . $titleId, 'kind' => self::FILM, 'volume' => null, 'number' => null, 'held_before' => false, 'file_ids' => []];
        }
        foreach ($extras as [$titleId, $extraKey]) {
            $identities[] = ['key' => 'extra:' . $titleId . ':' . $extraKey, 'kind' => self::EXTRA, 'volume' => null, 'number' => null, 'held_before' => false, 'file_ids' => []];
        }

        return $this->withOtherFiles($identities, $ownItems, $ownIds, array_keys($films), array_values($extras));
    }

    /**
     * The identities with only the files listed under them, the first identity of a file taking it,
     * and no identity left without a file.
     *
     * @param list<array{key: string, kind: string, volume: int|null, number: int|null, held_before: bool, file_ids: list<int>}> $identities
     * @param array<int, string> $lineOfFile
     * @return list<array{key: string, kind: string, volume: int|null, number: int|null, held_before: bool, file_ids: list<int>}>
     */
    public static function withTheirFiles(array $identities, array $lineOfFile): array
    {
        $kept = [];
        foreach ($identities as $identity) {
            $identity['file_ids'] = array_values(array_filter($identity['file_ids'], static fn(int $id): bool => ($lineOfFile[$id] ?? null) === $identity['key']));
            if ($identity['file_ids'] !== []) {
                $kept[] = $identity;
            }
        }

        return $kept;
    }

    /**
     * The episodes or tracks the items link now, in each item's order, then those they linked before.
     *
     * @param list<int> $itemIds
     * @return Result<list<array{key: string, kind: string, volume: int|null, number: int|null, held_before: bool, file_ids: list<int>}>>
     */
    private function entriesOf(array $itemIds): Result
    {
        if ($itemIds === []) {
            return Result::successWithArray([]);
        }
        $items = SqlBoundValues::of($itemIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $read = $this->runner->fetchAll(
            'SELECT l.media_entry_id, l.held_before, v.number AS volume, e.number, t.kind AS title_kind
               FROM (SELECT media_entry_id, 0 AS held_before, media_item_id, position FROM media_entry_items WHERE media_item_id IN (' . $items->sql . ')
                     UNION ALL
                     SELECT media_entry_id, 1 AS held_before, media_item_id, position FROM media_entry_item_history WHERE media_item_id IN (' . $items->sql . ')) l
               JOIN media_entries e ON e.id = l.media_entry_id
               JOIN media_volumes v ON v.id = e.media_volume_id
               JOIN media_titles t ON t.id = e.media_title_id
              ORDER BY l.held_before, l.media_item_id, l.position',
            $items->bindings,
            'FileHistoryIdentities entries',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $entries = [];
        foreach ($read->getValue() as $row) {
            $key = 'entry:' . RowCast::int($row['media_entry_id'] ?? null);
            if (isset($entries[$key])) {
                continue;
            }
            $entries[$key] = [
                'key' => $key,
                'kind' => RowCast::string($row['title_kind'] ?? '') === MediaKind::Music->titleKind() ? self::TRACK : self::EPISODE,
                'volume' => RowCast::nullableInt($row['volume'] ?? null),
                'number' => RowCast::nullableInt($row['number'] ?? null),
                'held_before' => RowCast::int($row['held_before'] ?? 0) === 1,
                'file_ids' => [],
            ];
        }

        return Result::successWithArray(array_values($entries));
    }

    /**
     * Fills in the files of the other lines of each identity.
     *
     * @param list<array{key: string, kind: string, volume: int|null, number: int|null, held_before: bool, file_ids: list<int>}> $identities
     * @param list<int> $ownItems
     * @param list<int> $ownIds
     * @param list<int> $films
     * @param list<array{int, string}> $extras
     * @return Result<list<array{key: string, kind: string, volume: int|null, number: int|null, held_before: bool, file_ids: list<int>}>>
     */
    private function withOtherFiles(array $identities, array $ownItems, array $ownIds, array $films, array $extras): Result
    {
        $entryIds = [];
        foreach ($identities as $identity) {
            if (str_starts_with($identity['key'], 'entry:')) {
                $entryIds[] = (int) substr($identity['key'], 6);
            }
        }
        $filesByKey = [];
        if ($entryIds !== []) {
            $entries = SqlBoundValues::of($entryIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $read = $this->runner->fetchAll(
                'SELECT l.media_entry_id AS entry_id, f.id
                   FROM (SELECT media_entry_id, media_item_id FROM media_entry_items WHERE media_entry_id IN (' . $entries->sql . ')
                         UNION
                         SELECT media_entry_id, media_item_id FROM media_entry_item_history WHERE media_entry_id IN (' . $entries->sql . ')) l
                   JOIN media_files f ON f.media_item_id = l.media_item_id
                  ORDER BY f.id DESC',
                $entries->bindings,
                'FileHistoryIdentities entry files',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue() as $row) {
                $filesByKey['entry:' . RowCast::int($row['entry_id'] ?? null)][] = [RowCast::int($row['id'] ?? null), null];
            }
        }
        foreach ($films as $titleId) {
            $read = $this->runner->fetchAll(
                'SELECT f.id, f.media_item_id FROM media_items mi JOIN media_files f ON f.media_item_id = mi.id
                  WHERE mi.media_title_id = :title AND mi.kind = :kind ORDER BY f.id DESC',
                [':title' => [$titleId, SQLITE3_INTEGER], ':kind' => [MediaItemKind::TITLE, SQLITE3_TEXT]],
                'FileHistoryIdentities film files',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue() as $row) {
                $filesByKey['film:' . $titleId][] = [RowCast::int($row['id'] ?? null), RowCast::int($row['media_item_id'] ?? null)];
            }
        }
        foreach ($extras as [$titleId, $extraKey]) {
            $read = $this->runner->fetchAll(
                'SELECT f.id, f.media_item_id FROM media_items mi JOIN media_files f ON f.media_item_id = mi.id
                  WHERE mi.media_title_id = :title AND mi.kind = :kind AND mi.extra_key = :extra_key ORDER BY f.id DESC',
                [':title' => [$titleId, SQLITE3_INTEGER], ':kind' => [MediaItemKind::EXTRA, SQLITE3_TEXT], ':extra_key' => [$extraKey, SQLITE3_TEXT]],
                'FileHistoryIdentities extra files',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue() as $row) {
                $filesByKey['extra:' . $titleId . ':' . $extraKey][] = [RowCast::int($row['id'] ?? null), RowCast::int($row['media_item_id'] ?? null)];
            }
        }

        $own = array_fill_keys($ownIds, true);
        $ownItemSet = array_fill_keys($ownItems, true);
        foreach ($identities as $index => $identity) {
            foreach ($filesByKey[$identity['key']] ?? [] as [$fileId, $itemId]) {
                if ($fileId > 0 && !isset($own[$fileId]) && ($itemId === null || !isset($ownItemSet[$itemId]))) {
                    $identities[$index]['file_ids'][] = $fileId;
                }
            }
        }

        return Result::successWithArray($identities);
    }
}
