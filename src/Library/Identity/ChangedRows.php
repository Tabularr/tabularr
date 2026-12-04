<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Library\Files\MediaFileRepository;

/**
 * The titles, volumes, entries, and files whose stored rows a sync or a merge changed.
 *
 * A row of the Media Table shows columns of all four, so each change is recorded at its own level
 * and reaches the rows that show it. A row that was read again and held the same values is never
 * recorded. {@see \App\Library\Scanner\ScanEnrichmentRunner} announces a scan's after its final
 * merge, and {@see \App\Tasks\System\ChangedRowsAnnouncer} those of a sync task.
 */
class ChangedRows
{
    /** Why {@see eachLiveFilePage()} failed, which the log shows. */
    public const string UNREAD = 'The files of the changed titles, seasons, and episodes could not be read, so open pages show those changes when they next load.';

    // An id is set by its key. A union copies the whole list for each id, which over 200,000 ids took 76 seconds.

    /** @var array<int, true> */
    private array $titleIds = [];

    /** @var array<int, true> */
    private array $volumeIds = [];

    /** @var array<int, true> */
    private array $entryIds = [];

    /** @var array<int, true> */
    private array $fileIds = [];

    public function title(int $mediaTitleId): void
    {
        if ($mediaTitleId > 0) {
            $this->titleIds[$mediaTitleId] = true;
        }
    }

    public function volume(int $mediaVolumeId): void
    {
        if ($mediaVolumeId > 0) {
            $this->volumeIds[$mediaVolumeId] = true;
        }
    }

    public function entry(int $mediaEntryId): void
    {
        if ($mediaEntryId > 0) {
            $this->entryIds[$mediaEntryId] = true;
        }
    }

    public function file(int $mediaFileId): void
    {
        if ($mediaFileId > 0) {
            $this->fileIds[$mediaFileId] = true;
        }
    }

    /** @param list<int> $mediaTitleIds */
    public function titles(array $mediaTitleIds): void
    {
        foreach ($mediaTitleIds as $mediaTitleId) {
            $this->title($mediaTitleId);
        }
    }

    public function absorb(self $other): void
    {
        $this->titleIds += $other->titleIds;
        $this->volumeIds += $other->volumeIds;
        $this->entryIds += $other->entryIds;
        $this->fileIds += $other->fileIds;
    }

    /**
     * Hands over every live file whose row shows something that changed, a page at a time: each
     * file given first, and then each live file of the titles, volumes, and entries given, read
     * for {@see SettingsRegistry::METADATA_MERGE_CHUNK} of them at a time. Each file is handed
     * over once.
     *
     * A merge of a whole library changes rows that show most of its files, and a list of all of
     * them ran a command line scan of a large library out of its 128 MB, so no more
     * than one page of file ids is held at once.
     *
     * A failed read stops the pages and is a failure rather than fewer files, so the caller logs
     * it. The files given were handed over before any read, because they need none.
     *
     * @param callable(list<int>): void $onPage takes each page of file ids
     * @param array<int, true> $heldTitleIds titles another announcement covers
     * @return Result<int> how many files were handed over
     */
    public function eachLiveFilePage(MediaFileRepository $files, callable $onPage, array $heldTitleIds = []): Result
    {
        $seen = new SeenFileIds();
        $handedOver = 0;
        $hand = static function (array $ids) use ($seen, $onPage, &$handedOver): void {
            $new = $seen->addNew(Cast::toPositiveIntList($ids));
            if ($new !== []) {
                $handedOver += count($new);
                $onPage($new);
            }
        };
        foreach (array_chunk($this->fileIds(), SettingsRegistry::METADATA_MERGE_CHUNK) as $page) {
            $hand($page);
        }

        $titleIds = array_values(array_filter($this->titleIds(), static fn(int $titleId): bool => !isset($heldTitleIds[$titleId])));
        $levels = ['titles' => $titleIds, 'volumes' => $this->volumeIds(), 'entries' => $this->entryIds()];
        foreach ($levels as $level => $ids) {
            foreach (array_chunk($ids, SettingsRegistry::METADATA_MERGE_CHUNK) as $chunk) {
                $result = match ($level) {
                    'titles' => $files->findLiveFileIdsByTitleIds($chunk),
                    'volumes' => $files->findLiveFileIdsByVolumeIds($chunk),
                    'entries' => $files->findLiveFileIdsByEntryIds($chunk),
                };
                if ($result->isFailure()) {
                    return Result::databaseFailure(self::UNREAD)->withCause($result);
                }
                $hand($result->getValue());
            }
        }

        return Result::successWithInt($handedOver);
    }

    /** @return list<int> */
    public function titleIds(): array
    {
        return array_keys($this->titleIds);
    }

    /** @return list<int> */
    public function volumeIds(): array
    {
        return array_keys($this->volumeIds);
    }

    /** @return list<int> */
    public function entryIds(): array
    {
        return array_keys($this->entryIds);
    }

    /** @return list<int> */
    public function fileIds(): array
    {
        return array_keys($this->fileIds);
    }

    /**
     * The form a scan lane writes into its closing summary.
     *
     * @return array{titles: list<int>, volumes: list<int>, entries: list<int>, files: list<int>}
     */
    public function toArray(): array
    {
        return [
            'titles' => $this->titleIds(),
            'volumes' => $this->volumeIds(),
            'entries' => $this->entryIds(),
            'files' => $this->fileIds(),
        ];
    }

    /** Reads what {@see toArray()} wrote. A missing or malformed list counts as empty. */
    public static function fromArray(mixed $data): self
    {
        $rows = new self();
        if (is_array($data)) {
            $rows->titleIds = self::keyed(Cast::toPositiveIntList($data['titles'] ?? null));
            $rows->volumeIds = self::keyed(Cast::toPositiveIntList($data['volumes'] ?? null));
            $rows->entryIds = self::keyed(Cast::toPositiveIntList($data['entries'] ?? null));
            $rows->fileIds = self::keyed(Cast::toPositiveIntList($data['files'] ?? null));
        }

        return $rows;
    }

    /**
     * @param list<int> $ids
     * @return array<int, true> the positive ids, keyed
     */
    private static function keyed(array $ids): array
    {
        $set = [];
        foreach ($ids as $id) {
            if ($id > 0) {
                $set[$id] = true;
            }
        }

        return $set;
    }
}
