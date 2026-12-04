<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Reads volumes and entries for `/api/v1/volumes`, `/api/v1/entries` and a title's volumes.
 */
final class VolumeQuery extends KeysetQuery
{
    /** Volumes order by number, and the volume of unknown number comes first. */
    public const array VOLUME_SORT_EXPRESSIONS = ['number' => 'IFNULL(v.number, -1)'];

    public const array ENTRY_SORT_EXPRESSIONS = ['number' => 'e.number'];

    /**
     * @return Result<list<array{record: VolumeRecord, keyset: array<string, scalar|null>}>>
     */
    public function volumePage(int $titleId, KeysetOrder $order, int $fetchLimit): Result
    {
        $page = $this->fetchPage(
            VolumeRecord::COLUMNS,
            'media_volumes v',
            ['v.media_title_id = :title_id'],
            [':title_id' => [$titleId, SQLITE3_INTEGER]],
            $order,
            $fetchLimit,
            'v1 volumes page',
        );
        if ($page->isFailure()) {
            return $page;
        }

        $records = [];
        foreach ($page->getValue() as $entry) {
            $records[] = ['record' => VolumeRecord::fromRow($entry['row']), 'keyset' => $entry['keyset']];
        }

        return Result::successWithArray($records, 'Volumes read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every volume of each title, by title id, ordered by number.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, list<VolumeRecord>>>
     */
    public function volumesOf(array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], 'No titles to read volumes for.', LogLevel::Debug);
        }
        // Bounded by the title ids of one page, at most 501, each with a few dozen volumes at most.
        $in = SqlFragment::inList('v.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            'SELECT /* bulk-read-allow */ ' . VolumeRecord::COLUMNS . ' FROM media_volumes v WHERE ' . $in->sql . ' ORDER BY IFNULL(v.number, -1), v.id',
            $in->bindings,
            'v1 volumes of titles',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $byTitle = [];
        foreach ($rows->getValue() as $row) {
            $volume = VolumeRecord::fromRow($row);
            $byTitle[$volume->titleId][] = $volume;
        }

        return Result::successWithArray($byTitle, 'Volumes of titles read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<VolumeRecord|null> */
    public function findVolume(int $id): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT ' . VolumeRecord::COLUMNS . ' FROM media_volumes v WHERE v.id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'v1 volume',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableObject(
            $found === null ? null : VolumeRecord::fromRow($found),
            VolumeRecord::class,
            'Volume ' . $id . ' read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @return Result<list<array{record: EntryRecord, keyset: array<string, scalar|null>}>>
     */
    public function entryPage(int $volumeId, KeysetOrder $order, int $fetchLimit): Result
    {
        $page = $this->fetchPage(
            EntryRecord::COLUMNS,
            'media_entries e',
            ['e.media_volume_id = :volume_id'],
            [':volume_id' => [$volumeId, SQLITE3_INTEGER]],
            $order,
            $fetchLimit,
            'v1 entries page',
        );
        if ($page->isFailure()) {
            return $page;
        }

        $records = [];
        foreach ($page->getValue() as $entry) {
            $records[] = ['record' => EntryRecord::fromRow($entry['row']), 'keyset' => $entry['keyset']];
        }

        return Result::successWithArray($records, 'Entries read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<EntryRecord|null> */
    public function findEntry(int $id): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT ' . EntryRecord::COLUMNS . ' FROM media_entries e WHERE e.id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'v1 entry',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableObject(
            $found === null ? null : EntryRecord::fromRow($found),
            EntryRecord::class,
            'Entry ' . $id . ' read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
