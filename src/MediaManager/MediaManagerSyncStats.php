<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Library\Identity\ChangedRows;

/**
 * Accumulates the counters of one media manager sync run.
 *
 * A synced title counts as updated when its own fields or its media manager row changed, or
 * when any of its file rows changed, and as unchanged otherwise. Both counts are derived from
 * one per-title ledger, so a title is counted once whichever of the three changed.
 *
 * A title a connection answered that it does not have is neither of these and no failure, because
 * the connection answered. It is counted by the connection's name, since another connection of the
 * same type may have the title.
 */
class MediaManagerSyncStats
{
    /** How many titles {@see failureLine()} and each of {@see notListedLines()} name before they count the rest. */
    public const int FAILURES_NAMED = 10;

    private int $skipped = 0;
    private int $failed = 0;

    /**
     * The first failed titles, each with why it failed, which {@see failureLine()} names.
     *
     * @var list<array{title: string, reason: string}>
     */
    private array $firstFailures = [];

    /** The titles the connections answered that they do not have. */
    private readonly UnlistedTitles $unlisted;

    /** @var array<array-key, list<string>> connection name to the first of those titles */
    private array $firstNotListed = [];

    /** How many titles the pass left for a library's next first fill, see {@see settledEveryTitle()}. */
    private int $leftOpen = 0;

    /** @var array<int, true> media_title_ids this run wrote a media manager row for */
    private array $syncedTitleIds = [];

    /** @var array<int, true> media_title_ids whose row, fields or files this run changed */
    private array $changedTitleIds = [];

    /** @var array<int, true> media_file_ids whose mediamanager_files row was upserted by this sync run */
    private array $upsertedFileIds = [];

    /** The rows of any level this run changed, which a scan announces to the Media Table. */
    private readonly ChangedRows $changedRows;

    /** @var array<int, array<int, true>> connection id to the remote tag ids its catalog renamed */
    private array $renamedTags = [];

    /** @var array<int, array<int, true>> connection id to the custom format ids its catalog renamed */
    private array $renamedCustomFormats = [];

    public function __construct()
    {
        $this->changedRows = new ChangedRows();
        $this->unlisted = new UnlistedTitles();
    }

    /**
     * File records the services handed over, against the ones this app could place.
     *
     * These two numbers are the only way a path-mapping failure is visible. Every other
     * counter here is about titles, and titles match on the external-id token in the
     * folder name, which keeps working while every file row fails to match, because that
     * half is exact path equality. Without these counters a run with `fetched` in the
     * thousands and `matched` at zero looks like a healthy run.
     */
    private int $filesFetched = 0;

    /**
     * Unmatched file records whose mapped path names a file this app indexed and saw leave.
     *
     * The mapping found the right place for them, and the media manager's next rescan of the
     * title updates them, so they say nothing about the path mapping.
     */
    private int $filesStale = 0;

    /** @var list<list<string>> The local paths of each file {@see recordUnmatchedFile()} kept. */
    private array $unmatchedFiles = [];

    /**
     * Album titles no media manager artist could be found for, which no probe answered.
     *
     * Nothing says the media manager lacks them, so they hold no "asked, no match" row and a
     * later pass looks for them again. The scan counts them in its closing sentence.
     *
     * @var array<int, true>
     */
    private array $unplacedTitleIds = [];

    /** @var array<int, true> the connections every held title of which the pass compared, with no request failed */
    private array $fullSyncs = [];

    /** Records that the pass was a full sync of the connection, but for the titles its caller held back. */
    public function noteFullSync(int $connectionId): void
    {
        if ($connectionId > 0) {
            $this->fullSyncs[$connectionId] = true;
        }
    }

    /** @return list<int> The connections {@see noteFullSync()} recorded. */
    public function fullSyncs(): array
    {
        return array_keys($this->fullSyncs);
    }

    /** Records an album title no artist could be found for, with no answer saying none owns it. */
    public function recordUnplacedTitle(int $mediaTitleId): void
    {
        if ($mediaTitleId > 0) {
            $this->unplacedTitleIds[$mediaTitleId] = true;
        }
    }

    /**
     * Takes back {@see recordUnplacedTitle()} for titles the pass let go after all, which no later pass
     * looks for.
     *
     * @param list<int> $mediaTitleIds
     */
    public function forgetUnplacedTitles(array $mediaTitleIds): void
    {
        $this->unplacedTitleIds = array_diff_key($this->unplacedTitleIds, array_fill_keys($mediaTitleIds, true));
    }

    /** @return list<int> */
    public function getUnplacedTitleIds(): array
    {
        return array_keys(array_diff_key($this->unplacedTitleIds, $this->syncedTitleIds));
    }

    /** @return list<int> media_title_ids this run wrote a media manager row for */
    public function getSyncedTitleIds(): array
    {
        return array_keys($this->syncedTitleIds);
    }

    public function incrementFilesFetched(): void
    {
        $this->filesFetched++;
    }

    public function getFilesFetched(): int
    {
        return $this->filesFetched;
    }

    public function incrementFilesStale(): void
    {
        $this->filesStale++;
    }

    public function getFilesStale(): int
    {
        return $this->filesStale;
    }

    /**
     * Keeps the local paths of a file the media manager lists and Tabularr holds no row of, for the
     * check that tells a file no scan has added yet from a wrong path mapping. Nothing is kept once
     * a file of the run matched, because that check is then not made, nor past the files it asks
     * the disk about.
     *
     * @param list<string> $localPaths
     */
    public function recordUnmatchedFile(array $localPaths): void
    {
        if ($this->upsertedFileIds !== []) {
            $this->unmatchedFiles = [];
        } elseif (count($this->unmatchedFiles) < SettingsRegistry::SERVARR_DISK_CHECK_FILES) {
            $this->unmatchedFiles[] = $localPaths;
        }
    }

    /** @return list<list<string>> the local paths of each file {@see recordUnmatchedFile()} kept */
    public function getUnmatchedFiles(): array
    {
        return $this->upsertedFileIds === [] ? $this->unmatchedFiles : [];
    }

    /**
     * Files fetched that resolved to a local media_file. Derived from the upsert ledger
     * rather than counted separately, so it cannot drift from what was actually written.
     */
    public function getFilesMatched(): int
    {
        return count($this->upsertedFileIds);
    }

    /** The rows of any level this run changed. */
    public function changedRows(): ChangedRows
    {
        return $this->changedRows;
    }

    /** Records a title whose media manager row this run wrote, and whether its row or fields changed. */
    public function recordSyncedTitle(int $mediaTitleId, bool $changed): void
    {
        $this->syncedTitleIds[$mediaTitleId] = true;
        if ($changed) {
            $this->changedTitleIds[$mediaTitleId] = true;
            $this->changedRows->title($mediaTitleId);
        }
    }

    /**
     * Records a file row that changed, which makes its title updated when this run synced it.
     * `$mediaTitleId` is 0 for a file counted under no title.
     */
    public function recordChangedFile(int $mediaFileId, int $mediaTitleId): void
    {
        $this->changedRows->file($mediaFileId);
        if ($mediaTitleId > 0) {
            $this->changedTitleIds[$mediaTitleId] = true;
        }
    }

    /**
     * Records the tags a connection's catalog gave another name. A title's own row holds tag ids,
     * so nothing in it changed, and every title carrying one shows the new name.
     *
     * @param list<int> $tagIds
     */
    public function recordRenamedTags(int $connectionId, array $tagIds): void
    {
        $this->renamedTags[$connectionId] = ($this->renamedTags[$connectionId] ?? []) + array_fill_keys($tagIds, true);
    }

    /** @param list<int> $tagIds */
    public function carriesRenamedTag(int $connectionId, array $tagIds): bool
    {
        return array_intersect_key($this->renamedTags[$connectionId] ?? [], array_fill_keys($tagIds, true)) !== [];
    }

    /**
     * Records the custom formats a connection's catalog gave another name, which each file
     * carrying one shows.
     *
     * @param list<int> $customFormatIds
     */
    public function recordRenamedCustomFormats(int $connectionId, array $customFormatIds): void
    {
        $this->renamedCustomFormats[$connectionId] = ($this->renamedCustomFormats[$connectionId] ?? []) + array_fill_keys($customFormatIds, true);
    }

    /** @param list<int> $customFormatIds */
    public function carriesRenamedCustomFormat(int $connectionId, array $customFormatIds): bool
    {
        return array_intersect_key($this->renamedCustomFormats[$connectionId] ?? [], array_fill_keys($customFormatIds, true)) !== [];
    }

    public function incrementSkipped(): void
    {
        $this->skipped++;
    }

    public function incrementFailed(): void
    {
        $this->failed++;
    }

    /**
     * Counts a title the pass could not read, and keeps it for the line that names the failed
     * titles when it is among the first.
     *
     * @param string $reason why, as the end of "<title> failed, because …", such as "Sonarr did not answer"
     */
    public function noteFailure(string $title, string $reason): void
    {
        $this->failed++;
        if (count($this->firstFailures) < self::FAILURES_NAMED) {
            $this->firstFailures[] = ['title' => $title, 'reason' => $reason];
        }
    }

    /**
     * The line that names the titles the pass could not read, each with its reason, and counts
     * the rest, or '' when no title failed.
     */
    public function failureLine(string $label): string
    {
        if ($this->failed === 0) {
            return '';
        }

        return sprintf(
            '%s could not read %s in this pass: %s.',
            $label,
            CountFormatter::withNoun($this->failed, 'title', 'titles'),
            self::firstAndRest(array_map(static fn(array $failure): string => '"' . $failure['title'] . '", because ' . $failure['reason'], $this->firstFailures), $this->failed),
        );
    }

    /**
     * The titles named one after another, and how many more there are of `$count`.
     *
     * @param list<string> $named
     */
    private static function firstAndRest(array $named, int $count): string
    {
        $rest = $count - count($named);
        if ($rest > 0) {
            $named[] = CountFormatter::withNoun($rest, 'more title', 'more titles') . ($named === [] ? '' : ' not named here');
        }

        return count($named) < 3 ? implode('; and ', $named) : implode('; ', array_slice($named, 0, -1)) . '; and ' . $named[count($named) - 1];
    }

    /**
     * Counts a title the connection named `$connection` answered that it does not have.
     *
     * Sonarr and Radarr find a title by its folder, so a corrected path mapping may find it after
     * all, and `$leavesLibraryOpen` then has the next plain scan ask again where the library has
     * had no first fill, see {@see settledEveryTitle()}. Lidarr finds an album by its track files.
     * `$libraryFolder` is the library folder that holds the title, or '' where none does.
     */
    public function noteNotListed(string $title, string $connection, bool $leavesLibraryOpen = true, string $libraryFolder = ''): void
    {
        $this->unlisted->add($connection, 1, $libraryFolder);
        if (count($this->firstNotListed[$connection] ?? []) < self::FAILURES_NAMED) {
            $this->firstNotListed[$connection][] = $title;
        }
        if ($leavesLibraryOpen) {
            $this->leftOpen++;
        }
    }

    /** Counts a title as skipped because its connection may not be asked in this run, as one that stopped answering may not. */
    public function noteNotAsked(): void
    {
        $this->skipped++;
        $this->leftOpen++;
    }

    /** The titles the connections answered that they do not have, for a reader and for a pass that notes what they have in common. */
    public function unlisted(): UnlistedTitles
    {
        return $this->unlisted;
    }

    /** @return list<string> a line for each connection that names the titles it does not have, and counts the rest */
    public function notListedLines(): array
    {
        $lines = [];
        foreach ($this->unlisted->byConnection() as $connection => $count) {
            $lines[] = sprintf(
                '%s does not have %s: %s.',
                $connection,
                CountFormatter::withNoun($count, 'title', 'titles'),
                self::firstAndRest(array_map(static fn(string $title): string => '"' . $title . '"', $this->firstNotListed[$connection] ?? []), $count),
            );
        }

        return $lines;
    }

    /**
     * Whether every title the pass covered is answered for good, so the libraries a forced pass read
     * need no first fill from the next plain scan. A title that failed, one whose connection could not
     * be asked, and one Sonarr or Radarr does not have at its folder are not.
     */
    public function settledEveryTitle(): bool
    {
        return $this->failed === 0 && $this->leftOpen === 0;
    }

    public function getUpdated(): int
    {
        return count($this->getUpdatedTitleIds());
    }

    /** @return list<int> media_title_ids this run synced and changed */
    public function getUpdatedTitleIds(): array
    {
        return array_keys(array_intersect_key($this->changedTitleIds, $this->syncedTitleIds));
    }

    public function getUnchanged(): int
    {
        return count($this->syncedTitleIds) - $this->getUpdated();
    }

    public function getSkipped(): int
    {
        return $this->skipped;
    }

    public function getFailed(): int
    {
        return $this->failed;
    }

    /**
     * Records a file this run matched and wrote, changed or not, for {@see getFilesMatched()}.
     * {@see recordChangedFile()} records the ones whose row changed.
     */
    public function recordUpsertedFile(int $mediaFileId): void
    {
        $this->upsertedFileIds[$mediaFileId] = true;
    }

    /** @return list<int> */
    public function getUpsertedFileIds(): array
    {
        return array_keys($this->upsertedFileIds);
    }

    /**
     * Every count and set of this run as plain values, which a wave 2 lane writes into its summary
     * so the scan's own process reads the pass as if it had run it, see {@see fromSummary()}.
     *
     * @return array<string, mixed>
     */
    public function toSummary(): array
    {
        return [
            'skipped' => $this->skipped,
            'failed' => $this->failed,
            'firstFailures' => $this->firstFailures,
            'unlisted' => $this->unlisted->toCounts(),
            'firstNotListed' => $this->firstNotListed,
            'leftOpen' => $this->leftOpen,
            'syncedTitleIds' => array_keys($this->syncedTitleIds),
            'changedTitleIds' => array_keys($this->changedTitleIds),
            'upsertedFileIds' => array_keys($this->upsertedFileIds),
            'changedRows' => $this->changedRows->toArray(),
            'renamedTags' => self::renamedPairs($this->renamedTags),
            'renamedCustomFormats' => self::renamedPairs($this->renamedCustomFormats),
            'filesFetched' => $this->filesFetched,
            'filesStale' => $this->filesStale,
            'unplacedTitleIds' => array_keys($this->unplacedTitleIds),
            'fullSyncs' => $this->fullSyncs(),
        ];
    }

    /**
     * The run {@see toSummary()} wrote. A value of the wrong type reads as nothing counted, as a
     * lane summary's malformed value does.
     */
    public static function fromSummary(mixed $summary): self
    {
        $stats = new self();
        if (!is_array($summary)) {
            return $stats;
        }
        $renamed = static function (mixed $value): array {
            $out = [];
            foreach (is_array($value) ? $value : [] as $pair) {
                $connectionId = is_array($pair) ? Cast::toInt($pair[0] ?? 0) : 0;
                if (is_array($pair) && $connectionId > 0) {
                    $out[$connectionId] = array_fill_keys(Cast::toPositiveIntList($pair[1] ?? null), true);
                }
            }

            return $out;
        };
        $stats->skipped = Cast::toInt($summary['skipped'] ?? 0);
        $stats->failed = Cast::toInt($summary['failed'] ?? 0);
        foreach (is_array($summary['firstFailures'] ?? null) ? $summary['firstFailures'] : [] as $failure) {
            if (is_array($failure)) {
                $stats->firstFailures[] = ['title' => Cast::toString($failure['title'] ?? ''), 'reason' => Cast::toString($failure['reason'] ?? '')];
            }
        }
        $stats->unlisted->absorb(UnlistedTitles::fromCounts($summary['unlisted'] ?? null));
        foreach (is_array($summary['firstNotListed'] ?? null) ? $summary['firstNotListed'] : [] as $connection => $titles) {
            $stats->firstNotListed[$connection] = is_array($titles) ? array_values(array_map(Cast::toString(...), $titles)) : [];
        }
        $stats->leftOpen = Cast::toInt($summary['leftOpen'] ?? 0);
        $stats->syncedTitleIds = array_fill_keys(Cast::toPositiveIntList($summary['syncedTitleIds'] ?? null), true);
        $stats->changedTitleIds = array_fill_keys(Cast::toPositiveIntList($summary['changedTitleIds'] ?? null), true);
        $stats->upsertedFileIds = array_fill_keys(Cast::toPositiveIntList($summary['upsertedFileIds'] ?? null), true);
        $stats->changedRows->absorb(ChangedRows::fromArray($summary['changedRows'] ?? null));
        $stats->renamedTags = $renamed($summary['renamedTags'] ?? null);
        $stats->renamedCustomFormats = $renamed($summary['renamedCustomFormats'] ?? null);
        $stats->filesFetched = Cast::toInt($summary['filesFetched'] ?? 0);
        $stats->filesStale = Cast::toInt($summary['filesStale'] ?? 0);
        $stats->unplacedTitleIds = array_fill_keys(Cast::toPositiveIntList($summary['unplacedTitleIds'] ?? null), true);
        $stats->fullSyncs = array_fill_keys(Cast::toPositiveIntList($summary['fullSyncs'] ?? null), true);

        return $stats;
    }

    /**
     * @param array<int, array<int, true>> $byConnection
     * @return list<array{int, list<int>}>
     */
    private static function renamedPairs(array $byConnection): array
    {
        $out = [];
        foreach ($byConnection as $connectionId => $ids) {
            $out[] = [$connectionId, array_keys($ids)];
        }

        return $out;
    }
}
