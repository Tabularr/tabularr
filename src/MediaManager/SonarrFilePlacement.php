<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\SqlBoundList;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * The episodes Sonarr has the files of some series on, by the rows Sonarr's sync wrote: an episode's
 * row names the record of the file Sonarr has on it, `mediamanager_entries.remote_file_id`, and a
 * file's row its own record, `mediamanager_files.remote_file_id`.
 *
 * A scan puts a file it finds on the episode its name numbers, which is another one than Sonarr's where
 * Sonarr kept a release's own name and a person or a scene mapping imported the file onto another episode,
 * and on none where the name holds no number. {@see SonarrFilePlacer} then puts the file on Sonarr's episode
 * as soon as a sync has read it, and until then the two differ. Every reader that takes Sonarr's episode for what a file holds asks here, so the matcher,
 * the card's warning, Reorder Files, and what a media server shows never disagree on it. A file whose
 * record no episode's row names is on the episode of its entry. See docs/METADATA_PROVIDERS.md "A file
 * Sonarr manages".
 */
final readonly class SonarrFilePlacement
{
    /**
     * @param array<int, non-empty-list<SonarrEpisode>> $byFile The episodes whose rows name a file's record,
     *        by the file's id, in the order of their numbers. Of two Sonarr connections that list the file,
     *        the one with the lowest id gives them, as {@see MediaManagerWinningRow} picks a row.
     * @param array<int, array<int, SonarrEpisode>> $pairs The entries of each file with the episode Sonarr has
     *        the file on for each, by the file's id and then by the entry, only for a file with an entry whose
     *        episode is another than its own. Almost no file is one, and a page of series has tens of
     *        thousands of files.
     * @param array<int, SonarrEpisode> $elsewhere The episode Sonarr has an entry's file on, by the entry,
     *        where it is another than the entry's own.
     * @param array<int, non-empty-list<SonarrEpisode>> $misplaced The episodes Sonarr has each file on whose media
     *        item holds other ones, or none, by the file's id.
     * @param array<int, true> $own The entries that hold a file Sonarr has on the entry's own episode.
     */
    private function __construct(
        private array $byFile,
        private array $pairs,
        private array $elsewhere,
        private array $misplaced,
        private array $own = [],
    ) {}

    /**
     * The episodes whose rows name the file's record, none where no row does.
     *
     * @return list<SonarrEpisode>
     */
    public function ofFile(int $fileId): array
    {
        return $this->byFile[$fileId] ?? [];
    }

    /**
     * The episodes Sonarr has each of these files on, for the files whose media item holds other
     * episodes, or none, which {@see SonarrFilePlacer} puts right.
     *
     * @param list<int> $fileIds
     * @return array<int, non-empty-list<SonarrEpisode>> By file.
     */
    public function misplaced(array $fileIds): array
    {
        return array_intersect_key($this->misplaced, array_fill_keys($fileIds, true));
    }

    /** The episode Sonarr has the entry's file on where it is another than the entry's own, null otherwise. */
    public function elsewhere(int $entryId): ?SonarrEpisode
    {
        return $this->elsewhere[$entryId] ?? null;
    }

    /**
     * The episode Sonarr has this one file of the entry on where it is another than the entry's own, null
     * otherwise. It differs from {@see elsewhere()} for an entry that holds the file Sonarr has on it
     * beside a copy Sonarr has on another episode.
     */
    public function fileElsewhere(int $fileId, int $entryId): ?SonarrEpisode
    {
        $episode = $this->pairs[$fileId][$entryId] ?? $this->elsewhere[$entryId] ?? null;

        return $episode?->entryId === $entryId ? null : $episode;
    }

    /**
     * The entry of the episode Sonarr has each copy on that stands on another entry beside the file
     * Sonarr has on that one, by the copy's file and its entry as `file:entry`. The matches of an entry
     * are of the file Sonarr has there, so such a copy is judged by the entry given here.
     *
     * @return array<string, int>
     */
    public function copiesOnAnotherEpisode(): array
    {
        $copies = [];
        foreach ($this->pairs as $fileId => $paired) {
            foreach (array_keys($paired) as $entryId) {
                $placed = $this->fileElsewhere($fileId, $entryId);
                if ($placed !== null && $this->elsewhere($entryId)?->entryId !== $placed->entryId) {
                    $copies[$fileId . ':' . $entryId] = $placed->entryId;
                }
            }
        }

        return $copies;
    }

    /**
     * Whether a file that no Sonarr episode row names stands on an entry beside the file Sonarr has on
     * the entry's own episode, as a copy whose record Sonarr keeps on no episode does after Sonarr's
     * rescan imported it onto an episode whose file was gone. Sonarr has only the other file on the
     * episode, so this one is judged by its own name, as a file Sonarr keeps no record of is.
     */
    public function besideTheEpisodesFile(int $fileId, int $entryId): bool
    {
        return !isset($this->byFile[$fileId]) && isset($this->own[$entryId]);
    }

    /** Whether Sonarr has the file of another entry on this entry's episode. */
    public function heldByAnother(int $entryId): bool
    {
        return array_any($this->elsewhere, static fn(SonarrEpisode $episode): bool => $episode->entryId === $entryId);
    }

    /**
     * Reads the placement of the live files of these series.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<self>
     */
    public static function ofTitles(SqliteStatementRunner $runner, array $titleIds): Result
    {
        $titles = SqlBoundList::in('me.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        // CROSS JOIN keeps each read inside the series. Without it the planner may start at the files.
        /* sql-identifier: the series are a bound list, and ConnectionInUseSql gives static SQL over a literal alias */
        $named = $runner->fetchAll(
            'SELECT mme.connection_id, mme.remote_file_id, mme.media_entry_id, mme.remote_id, mme.title, mme.release_date,
                    COALESCE(mme.volume_number, mv.number) AS season, COALESCE(mme.entry_number, me.number) AS number
               FROM media_entries me
              CROSS JOIN media_volumes mv ON mv.id = me.media_volume_id
              CROSS JOIN mediamanager_entries mme ON mme.media_entry_id = me.id
              WHERE ' . $titles->sql . ' AND mme.remote_file_id IS NOT NULL AND ' . ConnectionInUseSql::predicate('mme.connection_id') . '
              ORDER BY season, number, mme.media_entry_id',
            $titles->bindings,
            'the episodes whose Sonarr rows name a file record',
            LogCategory::forClass(self::class),
        );
        if ($named->isFailure()) {
            return $named;
        }
        $episodes = [];
        foreach ($named->getValue() as $row) {
            $episodes[self::record($row)][] = new SonarrEpisode(
                RowCast::int($row['media_entry_id'] ?? null),
                RowCast::int($row['remote_id'] ?? null),
                RowCast::nullableInt($row['season'] ?? null),
                RowCast::int($row['number'] ?? null),
                RowCast::string($row['title'] ?? null),
                RowCast::nullableString($row['release_date'] ?? null),
            );
        }
        unset($named);
        if ($episodes === []) {
            return Result::successWithObject(new self([], [], [], []), 'No Sonarr row names a file record.', LogLevel::Debug);
        }
        $holding = SqlBoundList::in('mi.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        // The read starts at the items and not at the episodes, because a file whose name holds no
        // episode is on an item of its own with none.
        /* sql-identifier: the series are a bound list, and ConnectionInUseSql gives static SQL over a literal alias */
        $files = $runner->fetchAll(
            'SELECT mf.id AS media_file_id, me.id AS media_entry_id, mmf.connection_id, mmf.remote_file_id
               FROM media_items mi
              CROSS JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
              CROSS JOIN mediamanager_files mmf ON mmf.media_file_id = mf.id
               LEFT JOIN media_entry_items mei ON mei.media_item_id = mi.id
               LEFT JOIN media_entries me ON me.id = mei.media_entry_id
               LEFT JOIN media_volumes mv ON mv.id = me.media_volume_id
              WHERE ' . $holding->sql . ' AND mmf.remote_file_id IS NOT NULL AND ' . ConnectionInUseSql::predicate('mmf.connection_id') . '
              ORDER BY mf.id, mmf.connection_id, mv.number, me.number, me.id',
            $holding->bindings,
            'the Sonarr records of the files of some series',
            LogCategory::forClass(self::class),
        );
        if ($files->isFailure()) {
            return $files;
        }
        $recordOf = [];
        $entriesOf = [];
        foreach ($files->getValue() as $row) {
            $fileId = RowCast::int($row['media_file_id'] ?? null);
            $record = self::record($row);
            if (isset($episodes[$record]) && ($recordOf[$fileId] ??= $record) === $record) {
                $entriesOf[$fileId] ??= [];
                if (($row['media_entry_id'] ?? null) !== null) {
                    $entriesOf[$fileId][] = RowCast::int($row['media_entry_id']);
                }
            }
        }
        unset($files);

        $byFile = array_map(static fn(string $record): array => $episodes[$record], $recordOf);
        $pairs = [];
        $own = [];
        $elsewhere = [];
        $misplaced = [];
        foreach ($entriesOf as $fileId => $entryIds) {
            $on = array_map(static fn(SonarrEpisode $episode): int => $episode->entryId, $byFile[$fileId]);
            if (array_diff($on, $entryIds) !== [] || array_diff($entryIds, $on) !== []) {
                $misplaced[$fileId] = $byFile[$fileId];
            }
            $paired = self::paired($entryIds, $byFile[$fileId]);
            foreach ($paired as $entryId => $episode) {
                if ($episode->entryId === $entryId) {
                    $own[$entryId] = true;
                } else {
                    $elsewhere[$entryId] ??= $episode;
                    $pairs[$fileId] = $paired;
                }
            }
        }

        // An entry with a file Sonarr has on the entry's own episode is not elsewhere, whatever episode
        // another of its files is on, because what is read of an entry is read of that file too, as of one
        // that holds the file Sonarr has on it beside a copy whose release name numbers this episode.
        return Result::successWithObject(
            new self($byFile, $pairs, array_diff_key($elsewhere, $own), $misplaced, $own),
            'Episodes Sonarr has the files on read.',
            LogLevel::Debug,
        );
    }

    /**
     * The episode of each entry of one file. A file that holds as many episodes as Sonarr has it on
     * pairs them in the order of their numbers, so S01E02 of a file named S01E02E03 that Sonarr
     * imported onto S01E03 and S01E04 is S01E03 and its S01E03 is S01E04. Where the two counts differ,
     * an entry Sonarr has the file on is that episode, and each other one takes the episode at its
     * place, or the last.
     *
     * @param list<int> $entryIds
     * @param non-empty-list<SonarrEpisode> $episodes
     * @return array<int, SonarrEpisode> By entry.
     */
    private static function paired(array $entryIds, array $episodes): array
    {
        $byEntry = [];
        foreach ($episodes as $episode) {
            $byEntry[$episode->entryId] = $episode;
        }
        $paired = [];
        foreach ($entryIds as $index => $entryId) {
            $atPlace = $episodes[min($index, count($episodes) - 1)];
            $paired[$entryId] = count($entryIds) === count($episodes) ? $atPlace : $byEntry[$entryId] ?? $atPlace;
        }

        return $paired;
    }

    /** @param array<string, mixed> $row */
    private static function record(array $row): string
    {
        return RowCast::int($row['connection_id'] ?? null) . ':' . RowCast::string($row['remote_file_id'] ?? null);
    }
}
