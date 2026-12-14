<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\Library\Extensions\FileTypeService;
use App\Library\Files\MediaWriteTransaction;

/**
 * Links each song of an album to its disc and track once mediainfo has read its tags. See
 * docs/METADATA_SOURCES.md "Music tags".
 *
 * The number comes from {@see AlbumTrackNumbers}, which weighs the tags, the file name and the
 * media servers across the whole album, so one album is always decided at once. The disc
 * becomes media_volumes.number and the track media_entries.number, relinking the song's item
 * when it sits elsewhere. `track_title` becomes media_entries.name and `disc_subtitle`
 * media_volumes.name, and the MusicBrainz ids and the mediainfo duration fill their entry
 * columns.
 *
 * A song that moves alone off a track no other song holds takes that track with it, renumbered,
 * so the move leaves no empty track and the track's Lidarr and media server rows follow the song.
 * Songs that leave a shared track together for one number take it along the same way. A song
 * that moves onto another track brings its own media server rows.
 *
 * An item that also held a cover or another file that carries no media gives it to the title's
 * own item when the song takes a track, so the track holds the song alone.
 *
 * It writes one album per {@see MediaWriteTransaction}, never guesses, touches live files only
 * and is idempotent. It skips an item carrying more than one live song, because relinking it
 * would merge tracks. An enrichment field is filled only when the entry column is still NULL,
 * so a value the merge set from a higher-precedence source such as Lidarr or Plex is kept,
 * except on a track a song just moved onto alone, which takes that song's tags.
 *
 * {@see refineFiles()} decides the albums of the files the mediainfo step just tagged.
 * {@see refineTitles()} decides the albums a media server pass found numbered differently.
 * {@see sweepAll()} decides every album for the force-mediainfo scan phase. It is never called
 * at boot, because a sweep over a large library takes longer than a FrankenPHP worker may spend
 * before reaching frankenphp_handle_request().
 */
class MusicTagIdentityRefiner
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $runner;
    private readonly int $sweepBatchSize;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaIdentityRepository $mediaIdentityRepository,
        private readonly MediaWriteTransaction $mediaWriteTransaction,
        private readonly LoggerInterface $logger,
        int $sweepBatchSize = SettingsRegistry::MUSIC_IDENTITY_SWEEP_BATCH_SIZE,
    ) {
        // A non-positive override would make the keyset loop fetch empty batches and stall
        // progress, so it falls back to the registry default.
        $this->sweepBatchSize = $sweepBatchSize > 0
            ? $sweepBatchSize
            : SettingsRegistry::MUSIC_IDENTITY_SWEEP_BATCH_SIZE;
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $this->logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * The whole-library sweep, which the force-mediainfo phase needs after re-tagging a whole
     * scope.
     *
     * @param (callable(int): void)|null $onProgress See {@see refine()}.
     * @return Result<int> number of files reconciled
     */
    public function sweepAll(?callable $onProgress = null): Result
    {
        return $this->refine(null, $onProgress);
    }

    /**
     * Reconciles the albums of a specific set of files, the ids the mediainfo scan-enrichment
     * step touched. An id that is already reconciled costs nothing.
     *
     * @param list<int> $mediaFileIds
     * @return Result<int>
     */
    public function refineFiles(array $mediaFileIds): Result
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $mediaFileIds), static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return Result::successWithInt(0, 'No file IDs to refine.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->refine($ids);
    }

    /**
     * Decides whole albums again, the ones a media server pass numbered differently from their
     * stored tracks. A title that is not an album is ignored.
     *
     * @param list<int> $mediaTitleIds
     * @return Result<int> number of files reconciled
     */
    public function refineTitles(array $mediaTitleIds): Result
    {
        $reconciled = 0;
        foreach (array_values(array_unique(array_filter($mediaTitleIds, static fn(int $id): bool => $id > 0))) as $titleId) {
            $reconciled += $this->refineTitle($titleId, []);
        }
        if ($reconciled > 0) {
            $this->logger->verbose('Renumbered ' . $reconciled . ' track(s) the media servers number differently.', LogCategory::forClass(self::class));
        }

        return Result::successWithInt($reconciled, 'Refinement complete.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param non-empty-list<int>|null $mediaFileIds Null asks for a whole-library sweep.
     * @param (callable(int): void)|null $onProgress Called once per batch with the running count
     *        of candidates examined, including rows it skips. A sweep whose rows are all skipped
     *        reconciles nothing and would otherwise look like a hang.
     *        There is no total, because obtaining one means a COUNT over the same predicate and a
     *        scan may not add a query to describe itself. See docs/LIBRARY_SCAN_CONTRACT.md. A
     *        rising count with no denominator is the honest shape.
     * @return Result<int>
     */
    private function refine(
        ?array    $mediaFileIds,
        ?callable $onProgress = null,
    ): Result {
        $reconciled = 0;
        $afterFileId = 0;
        $examined = 0;
        /** @var array<int, true> $decidedTitles */
        $decidedTitles = [];

        // It keyset-paginates by media_files.id, so a whole-library sweep never holds more than
        // one bounded batch in memory. A reconciled row drops out of the needs-work predicate and
        // a skipped row falls behind the advancing cursor, so the loop always makes forward
        // progress and terminates. Each album is decided once per run, at its first candidate.
        while (true) {
            $candidatesResult = $this->findCandidates($mediaFileIds, $afterFileId, $this->sweepBatchSize);
            if ($candidatesResult->isFailure()) {
                return $candidatesResult;
            }
            $candidates = $candidatesResult->getValue();
            if ($candidates === []) {
                break;
            }

            /** @var array<int, array<int, true>> $candidatesByTitle */
            $candidatesByTitle = [];
            foreach ($candidates as $candidate) {
                $fileId = RowCast::int($candidate['file_id'] ?? null);
                $afterFileId = max($afterFileId, $fileId);
                $titleId = RowCast::int($candidate['title_id'] ?? null);
                if ($titleId > 0 && !isset($decidedTitles[$titleId])) {
                    $candidatesByTitle[$titleId][$fileId] = true;
                }
            }
            foreach ($candidatesByTitle as $titleId => $candidateFileIds) {
                $decidedTitles[$titleId] = true;
                $reconciled += $this->refineTitle($titleId, $candidateFileIds);
            }

            // Once per batch rather than once per file, because the batch is the natural
            // cadence here and the downstream reporter coalesces anyway.
            $examined += count($candidates);
            if ($onProgress !== null) {
                $onProgress($examined);
            }

            // A short batch means the cursor reached the end of the candidate set.
            if (count($candidates) < $this->sweepBatchSize) {
                break;
            }
        }

        if ($reconciled > 0) {
            $this->logger->verbose('Reconciled ' . $reconciled . ' track(s) from tags.', LogCategory::forClass(self::class));
        }

        return Result::successWithInt($reconciled, 'Refinement complete.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Live music files whose album may need deciding: the file is not linked to its tag's
     * entry, that entry is missing enrichment the tags can fill, or another song of the album
     * carries the same tag position. It drives off the small `mediainfo_music_tags` table rather
     * than `media_files`.
     *
     * It returns at most $limit rows, ordered by media_files.id and starting strictly after
     * $afterFileId, so {@see refine()} keyset-paginates the whole-library sweep without
     * materializing every candidate at once. media_file_id is UNIQUE in mediainfo_music_tags, so mf.id
     * is a unique, gap-tolerant cursor key.
     *
     * @param non-empty-list<int>|null $mediaFileIds
     * @return Result<list<array<string, mixed>>>
     */
    private function findCandidates(?array $mediaFileIds, int $afterFileId, int $limit): Result
    {
        $params = [
            ':after_file_id' => [$afterFileId, SQLITE3_INTEGER],
            ':batch_limit' => [$limit, SQLITE3_INTEGER],
            ':title_kind' => [MediaKind::Music->titleKind(), SQLITE3_TEXT],
        ];
        $idFilter = '';
        if ($mediaFileIds !== null) {
            $in = SqlFragment::placeholders(array_values($mediaFileIds), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $params += $in->bindings;
            $idFilter = ' AND mf.id IN (' . $in->sql . ')';
        }

        $linkedToTagEntry
            = 'SELECT 1 FROM media_entry_items mei
               JOIN media_entries me ON me.id = mei.media_entry_id
               JOIN media_volumes mv ON mv.id = me.media_volume_id
              WHERE mei.media_item_id = mf.media_item_id
                AND me.media_title_id = mi.media_title_id
                AND mv.number = COALESCE(mm.part_position, 1)
                AND me.number = mm.track_position';

        $sql
            = 'SELECT mf.id AS file_id, mi.media_title_id AS title_id
               FROM mediainfo_music_tags mm
               JOIN media_files mf ON mf.id = mm.media_file_id
               JOIN media_items mi ON mi.id = mf.media_item_id
               JOIN media_titles mt ON mt.id = mi.media_title_id
               LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id
              WHERE mf.deleted_at IS NULL
                AND mf.id > :after_file_id
                AND mt.kind = :title_kind
                AND mm.track_position IS NOT NULL' . $idFilter . '
                AND (
                    NOT EXISTS (' . $linkedToTagEntry . ')
                    OR EXISTS (' . $linkedToTagEntry . '
                        AND (
                            (me.name IS NULL AND mm.track_title IS NOT NULL)
                            OR ((me.duration IS NULL OR me.duration <= 0) AND mg.duration > 0)
                            OR (me.musicbrainz_recording_id IS NULL AND mm.musicbrainz_recording_id IS NOT NULL)
                            OR (me.musicbrainz_track_id IS NULL AND mm.musicbrainz_track_id IS NOT NULL)
                            OR (me.musicbrainz_work_id IS NULL AND mm.musicbrainz_work_id IS NOT NULL)
                        )
                    )
                    OR EXISTS (
                        SELECT 1 FROM media_items sib_item
                          JOIN media_files sib_file ON sib_file.media_item_id = sib_item.id
                                                   AND sib_file.deleted_at IS NULL AND sib_file.id <> mf.id
                          JOIN mediainfo_music_tags sib_tags ON sib_tags.media_file_id = sib_file.id
                         WHERE sib_item.media_title_id = mi.media_title_id
                           AND sib_tags.track_position = mm.track_position
                           AND COALESCE(sib_tags.part_position, 1) = COALESCE(mm.part_position, 1)
                    )
                )
              ORDER BY mf.id
              LIMIT :batch_limit';

        /* sql-identifier: the scope is a literal predicate built above, with every value bound */
        return $this->runner->fetchAll($sql, $params, 'candidates', LogCategory::forClass(self::class));
    }

    /**
     * Decides one album and writes the result in one transaction. A failed album writes
     * nothing and counts nothing.
     *
     * @param array<int, true> $candidateFileIds files counted as reconciled once their entry is
     *        enriched, because the candidate predicate already found their entry lacking
     * @return int files relinked, renumbered or enriched
     */
    private function refineTitle(int $titleId, array $candidateFileIds): int
    {
        $songs = $this->loadSongs($titleId);
        if ($songs === []) {
            return 0;
        }
        $positions = AlbumTrackNumbers::decide(array_map(
            static fn(array $song): AlbumTrackFile => $song['facts'],
            array_values($songs),
        ));
        if ($positions === []) {
            return 0;
        }

        $now = DbClock::now();
        $count = 0;
        $outcome = $this->mediaWriteTransaction->run(function () use ($titleId, $songs, $positions, $candidateFileIds, $now, &$count): Result {
            $count = 0;
            $layout = $this->loadLayout($titleId);
            if ($layout === null) {
                return Result::databaseFailure('could not read the album tracks.')->withCategory(LogCategory::forClass(self::class));
            }
            /** @var array<int, int> $moved file id to the entry it now sits on */
            $moved = [];
            /** @var array<int, int> $fileByItem */
            $fileByItem = [];
            foreach ($songs as $songFileId => $songRow) {
                $fileByItem[$songRow['item_id']] = $songFileId;
            }

            // A song bound for a number no track holds goes first. Alone on its track, or with
            // only songs bound for the same number, it takes the track along, renumbered, which
            // frees the old number for a song that belongs there. Sharing its track otherwise,
            // it moves to a new one, and the last songs to leave a shared track then take that
            // track along in turn.
            do {
                $progress = false;
                foreach ($positions as $fileId => $position) {
                    $song = $songs[$fileId];
                    $key = self::key($position);
                    $current = $layout['links'][$song['item_id']] ?? [];
                    if (isset($moved[$fileId]) || $current === [($layout['entries'][$key] ?? 0)] || isset($layout['entries'][$key])) {
                        continue;
                    }
                    $riders = count($current) === 1 ? self::ridersOf($key, $layout['members'][$current[0]] ?? [], $fileByItem, $positions, $moved) : [];
                    if ($riders !== []) {
                        $volumeId = $this->mediaIdentityRepository->findOrCreateMediaVolume($titleId, $position['disc'], $now);
                        if ($volumeId < 1 || !$this->renumberEntry($current[0], $volumeId, $position['track'], $now)) {
                            return Result::databaseFailure('could not renumber a track.')->withCategory(LogCategory::forClass(self::class));
                        }
                        $layout['entries'] = array_filter($layout['entries'], static fn(int $entryId): bool => $entryId !== $current[0]);
                        $layout['entries'][$key] = $current[0];
                        foreach ($riders as $riderId) {
                            $moved[$riderId] = $current[0];
                        }
                    } else {
                        $failure = $this->relinkSong($titleId, $fileId, $song, $position, $layout, $moved, $now);
                        if ($failure !== null) {
                            return Result::databaseFailure($failure)->withCategory(LogCategory::forClass(self::class));
                        }
                    }
                    $progress = true;
                }
            } while ($progress);

            // A song bound for a track another song holds joins it.
            foreach ($positions as $fileId => $position) {
                $song = $songs[$fileId];
                $entryId = $layout['entries'][self::key($position)] ?? null;
                if (isset($moved[$fileId]) || ($entryId !== null && ($layout['links'][$song['item_id']] ?? []) === [$entryId])) {
                    continue;
                }
                $failure = $this->relinkSong($titleId, $fileId, $song, $position, $layout, $moved, $now);
                if ($failure !== null) {
                    return Result::databaseFailure($failure)->withCategory(LogCategory::forClass(self::class));
                }
            }

            foreach ($positions as $fileId => $position) {
                $song = $songs[$fileId];
                $entryId = $moved[$fileId] ?? ($layout['entries'][self::key($position)] ?? 0);
                $alone = isset($moved[$fileId]) && ($layout['holders'][$entryId] ?? 1) === 1;
                $changed = $this->enrichEntry($entryId, $song, $alone, $now);
                if ($changed === null) {
                    return Result::databaseFailure('entry enrichment failed.')->withCategory(LogCategory::forClass(self::class));
                }
                if ($song['disc_subtitle'] !== null && !$this->fillVolumeName($entryId, $song['disc_subtitle'], $now)) {
                    return Result::databaseFailure('volume name fill failed.')->withCategory(LogCategory::forClass(self::class));
                }
                if (isset($moved[$fileId]) || ($changed && isset($candidateFileIds[$fileId]))) {
                    $count++;
                }
            }

            return Result::success('album reconciled.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        });

        if (!$outcome instanceof Result || $outcome->isFailure()) {
            $this->logger->warning('Refine failed for album ' . $titleId . ': ' . ($outcome instanceof Result ? $outcome->getMessage() : 'transaction failed.'), LogCategory::forClass(self::class));
            return 0;
        }

        return $count;
    }

    /**
     * The album's songs that can be decided: live primary audio files with a tags row, each
     * the only song of its item. `companions` are the live files on the item that carry no media.
     *
     * @return array<int, array{item_id: int, companions: list<int>, facts: AlbumTrackFile, track_title: ?string, disc_subtitle: ?string,
     *     mb_recording: ?string, mb_track: ?string, mb_work: ?string, duration: ?float}>
     */
    private function loadSongs(int $titleId): array
    {
        $result = $this->runner->fetchAll(
            'SELECT mf.id AS file_id, mf.filename AS filename, mf.file_extension AS extension, mf.media_item_id AS item_id,
                    mm.media_file_id AS tagged, mm.part_position AS disc, mm.track_position AS track,
                    mm.track_title AS track_title, mm.disc_subtitle AS disc_subtitle,
                    mm.musicbrainz_recording_id AS mb_recording, mm.musicbrainz_track_id AS mb_track,
                    mm.musicbrainz_work_id AS mb_work, mg.duration AS duration_seconds
               FROM media_items mi
               JOIN media_titles mt ON mt.id = mi.media_title_id
               JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
               LEFT JOIN mediainfo_music_tags mm ON mm.media_file_id = mf.id
               LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id
              WHERE mi.media_title_id = :title_id AND mt.kind = :title_kind
              ORDER BY mf.id',
            [':title_id' => [$titleId, SQLITE3_INTEGER], ':title_kind' => [MediaKind::Music->titleKind(), SQLITE3_TEXT]],
            'album songs',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return [];
        }
        /** @var array<int, list<int>> $companions by item */
        $companions = [];
        foreach ($result->getValue() as $row) {
            $extension = RowCast::string($row['extension'] ?? '');
            if ($extension !== '' && !FileTypeService::isPrimaryMediaExtension($extension)) {
                $companions[RowCast::int($row['item_id'] ?? null)][] = RowCast::int($row['file_id'] ?? null);
            }
        }
        $rows = array_values(array_filter(
            $result->getValue(),
            static fn(array $row): bool => FileTypeService::isPrimaryAudioExtension(RowCast::string($row['extension'] ?? '')),
        ));
        /** @var array<int, int> $songsPerItem */
        $songsPerItem = [];
        foreach ($rows as $row) {
            $itemId = RowCast::int($row['item_id'] ?? null);
            $songsPerItem[$itemId] = ($songsPerItem[$itemId] ?? 0) + 1;
        }
        $rows = array_values(array_filter(
            $rows,
            static fn(array $row): bool => ($row['tagged'] ?? null) !== null && $songsPerItem[RowCast::int($row['item_id'] ?? null)] === 1,
        ));
        if ($rows === []) {
            return [];
        }
        $servers = $this->serverPositions(array_map(static fn(array $row): int => RowCast::int($row['file_id'] ?? null), $rows));

        $songs = [];
        foreach ($rows as $row) {
            $fileId = RowCast::int($row['file_id'] ?? null);
            $disc = RowCast::nullableInt($row['disc'] ?? null);
            $duration = RowCast::nullableFloat($row['duration_seconds'] ?? null);
            $songs[$fileId] = [
                'item_id' => RowCast::int($row['item_id'] ?? null),
                'companions' => $companions[RowCast::int($row['item_id'] ?? null)] ?? [],
                // The disc defaults to 1, which matches Plex's parentIndex and prevents split
                // volumes.
                'facts' => new AlbumTrackFile(
                    $fileId,
                    $disc !== null && $disc > 0 ? $disc : 1,
                    RowCast::nullableInt($row['track'] ?? null),
                    TrackFileNameNumber::parse(RowCast::string($row['filename'] ?? '')),
                    $servers[$fileId] ?? [],
                ),
                'track_title' => RowCast::nullableString($row['track_title'] ?? null),
                'disc_subtitle' => RowCast::nullableString($row['disc_subtitle'] ?? null),
                'mb_recording' => RowCast::nullableString($row['mb_recording'] ?? null),
                'mb_track' => RowCast::nullableString($row['mb_track'] ?? null),
                'mb_work' => RowCast::nullableString($row['mb_work'] ?? null),
                'duration' => $duration !== null && $duration > 0 ? $duration : null,
            ];
        }

        return $songs;
    }

    /**
     * The disc and track each media server connection in use listing a file gives it. A server's file
     * row and its track row share the remote id, wherever the track row is attached.
     *
     * @param list<int> $fileIds
     * @return array<int, list<array{disc: int, track: int}|null>>
     */
    private function serverPositions(array $fileIds): array
    {
        $positions = [];
        foreach (array_chunk($fileIds, 500) as $chunk) {
            $in = SqlBoundValues::of($chunk, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            /* sql-identifier: ConnectionInUseSql and the winning row builders give static SQL over literal aliases */
            $result = $this->runner->fetchAll(
                'SELECT msf.media_file_id AS file_id, mse.volume_number AS disc, mse.entry_number AS track
                   FROM mediaserver_files msf
                   LEFT JOIN mediaserver_entries mse ON mse.connection_id = msf.connection_id AND mse.remote_id = msf.remote_id
                        AND ' . ConnectionInUseSql::predicate('mse.connection_id') . '
                  WHERE msf.media_file_id IN (' . $in->sql . ') AND ' . ConnectionInUseSql::predicate('msf.connection_id'),
                $in->bindings,
                'server track numbers',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                continue;
            }
            foreach ($result->getValue() as $row) {
                $track = RowCast::nullableInt($row['track'] ?? null);
                $disc = RowCast::nullableInt($row['disc'] ?? null);
                $positions[RowCast::int($row['file_id'] ?? null)][] = $track === null
                    ? null
                    : ['disc' => $disc !== null && $disc > 0 ? $disc : 1, 'track' => $track];
            }
        }

        return $positions;
    }

    /**
     * The album's entries by position, each item's entry links, and how many items each entry
     * holds and which. Null when the read failed.
     *
     * @return array{entries: array<string, int>, links: array<int, list<int>>, holders: array<int, int>, members: array<int, array<int, true>>}|null
     */
    private function loadLayout(int $titleId): ?array
    {
        $entries = $this->runner->fetchAll(
            'SELECT me.id AS entry_id, mv.number AS disc, me.number AS track
               FROM media_entries me JOIN media_volumes mv ON mv.id = me.media_volume_id
              WHERE me.media_title_id = :title_id',
            [':title_id' => [$titleId, SQLITE3_INTEGER]],
            'album entries',
            LogCategory::forClass(self::class),
        );
        $links = $this->runner->fetchAll(
            'SELECT media_item_id AS item_id, media_entry_id AS entry_id
               FROM media_entry_items WHERE media_title_id = :title_id ORDER BY media_item_id, position',
            [':title_id' => [$titleId, SQLITE3_INTEGER]],
            'album entry links',
            LogCategory::forClass(self::class),
        );
        if ($entries->isFailure() || $links->isFailure()) {
            return null;
        }
        $layout = ['entries' => [], 'links' => [], 'holders' => [], 'members' => []];
        foreach ($entries->getValue() as $row) {
            $layout['entries'][RowCast::int($row['disc'] ?? null) . '.' . RowCast::int($row['track'] ?? null)] = RowCast::int($row['entry_id'] ?? null);
        }
        foreach ($links->getValue() as $row) {
            $entryId = RowCast::int($row['entry_id'] ?? null);
            $itemId = RowCast::int($row['item_id'] ?? null);
            $layout['links'][$itemId][] = $entryId;
            $layout['holders'][$entryId] = ($layout['holders'][$entryId] ?? 0) + 1;
            $layout['members'][$entryId][$itemId] = true;
        }

        return $layout;
    }

    /**
     * Links a song's item to the track at its position, creating the track when none is there,
     * and moves the song's server rows along. Returns the failure, or null.
     *
     * @param array{item_id: int, companions: list<int>, ...} $song
     * @param array{disc: int, track: int} $position
     * @param array{entries: array<string, int>, links: array<int, list<int>>, holders: array<int, int>, members: array<int, array<int, true>>} $layout
     * @param array<int, int> $moved
     */
    private function relinkSong(int $titleId, int $fileId, array $song, array $position, array &$layout, array &$moved, string $now): ?string
    {
        $itemId = $song['item_id'];
        $key = self::key($position);
        $current = $layout['links'][$itemId] ?? [];
        $entryId = $layout['entries'][$key] ?? null;
        if ($entryId === null) {
            $volumeId = $this->mediaIdentityRepository->findOrCreateMediaVolume($titleId, $position['disc'], $now);
            $entryId = $volumeId < 1 ? null : $this->mediaIdentityRepository->findOrCreateMediaEntry($titleId, $volumeId, $position['track'], $now);
            if ($entryId === null || $entryId < 1) {
                return 'could not resolve track entry.';
            }
            $layout['entries'][$key] = $entryId;
        }
        $relink = $this->mediaIdentityRepository->replaceItemEntryLinks($itemId, $titleId, [$entryId], $now);
        if ($relink->isFailure()) {
            return 'relink: ' . $relink->getMessage();
        }
        if ($song['companions'] !== [] && !$this->moveToTitleItem($titleId, $song['companions'], $now)) {
            return 'could not move the companion files.';
        }
        foreach ($current as $oldEntryId) {
            $layout['holders'][$oldEntryId] = max(0, ($layout['holders'][$oldEntryId] ?? 0) - 1);
            unset($layout['members'][$oldEntryId][$itemId]);
        }
        $layout['holders'][$entryId] = ($layout['holders'][$entryId] ?? 0) + 1;
        $layout['members'][$entryId][$itemId] = true;
        $layout['links'][$itemId] = [$entryId];
        if (!$this->followSong($fileId, $current, $entryId, $layout['holders'])) {
            return 'could not move the track rows.';
        }
        $moved[$fileId] = $entryId;

        return null;
    }

    /**
     * Moves files onto the title's own item, found or created. The song's item is an entry item
     * by now, so it is never the one found.
     *
     * @param list<int> $fileIds
     */
    private function moveToTitleItem(int $titleId, array $fileIds, string $now): bool
    {
        $titleItem = $this->mediaIdentityRepository->findOrCreateTitleItem($titleId, 1, $now);
        if ($titleItem->isFailure()) {
            return false;
        }
        foreach ($fileIds as $fileId) {
            $moved = $this->runner->execute(
                'UPDATE media_files SET media_item_id = :item_id WHERE id = :file_id',
                [':item_id' => [$titleItem->getValue(), SQLITE3_INTEGER], ':file_id' => [$fileId, SQLITE3_INTEGER]],
                'move companion to the title',
                LogCategory::forClass(self::class),
            );
            if ($moved->isFailure()) {
                return false;
            }
        }

        return true;
    }

    /**
     * The songs that take their track along to `$key` together: every item the track holds,
     * when each is a song still to move and bound for that number. Empty otherwise, so a track
     * that also holds a song staying, bound elsewhere or not decided here stays where it is.
     *
     * @param array<int, true> $members the items the track holds
     * @param array<int, int> $fileByItem
     * @param array<int, array{disc: int, track: int}> $positions
     * @param array<int, int> $moved
     * @return list<int> file ids
     */
    private static function ridersOf(string $key, array $members, array $fileByItem, array $positions, array $moved): array
    {
        $riders = [];
        foreach (array_keys($members) as $itemId) {
            $fileId = $fileByItem[$itemId] ?? null;
            if ($fileId === null || isset($moved[$fileId]) || !isset($positions[$fileId]) || self::key($positions[$fileId]) !== $key) {
                return [];
            }
            $riders[] = $fileId;
        }

        return $riders;
    }

    /** @param array{disc: int, track: int} $position */
    private static function key(array $position): string
    {
        return $position['disc'] . '.' . $position['track'];
    }

    private function renumberEntry(int $entryId, int $volumeId, int $track, string $now): bool
    {
        return $this->runner->execute(
            'UPDATE media_entries SET media_volume_id = :volume_id, number = :number, updated_at = :now WHERE id = :entry_id',
            [
                ':volume_id' => [$volumeId, SQLITE3_INTEGER],
                ':number' => [$track, SQLITE3_INTEGER],
                ':now' => [$now, SQLITE3_TEXT],
                ':entry_id' => [$entryId, SQLITE3_INTEGER],
            ],
            'renumber track',
            LogCategory::forClass(self::class),
        )->isSuccess();
    }

    /**
     * Moves a relinked song's media server track rows onto its new entry, and the Lidarr rows of
     * a track it left empty, where the new entry holds none for that connection.
     *
     * @param list<int> $oldEntryIds
     * @param array<int, int> $holders
     */
    private function followSong(int $fileId, array $oldEntryIds, int $entryId, array $holders): bool
    {
        $serverRows = $this->runner->fetchAll(
            'SELECT connection_id, remote_id FROM mediaserver_files WHERE media_file_id = :file_id AND remote_id IS NOT NULL',
            [':file_id' => [$fileId, SQLITE3_INTEGER]],
            'song server rows',
            LogCategory::forClass(self::class),
        );
        if ($serverRows->isFailure()) {
            return false;
        }
        foreach ($serverRows->getValue() as $row) {
            $moved = $this->runner->execute(
                'UPDATE mediaserver_entries SET media_entry_id = :entry_id
                  WHERE connection_id = :connection_id AND remote_id = :remote_id AND media_entry_id IS NOT :entry_id',
                [
                    ':entry_id' => [$entryId, SQLITE3_INTEGER],
                    ':connection_id' => [RowCast::int($row['connection_id'] ?? null), SQLITE3_INTEGER],
                    ':remote_id' => [RowCast::string($row['remote_id'] ?? ''), SQLITE3_TEXT],
                ],
                'move song server row',
                LogCategory::forClass(self::class),
            );
            if ($moved->isFailure()) {
                return false;
            }
        }
        foreach ($oldEntryIds as $oldEntryId) {
            if ($oldEntryId === $entryId || ($holders[$oldEntryId] ?? 0) > 0) {
                continue;
            }
            $moved = $this->runner->execute(
                'UPDATE mediamanager_entries SET media_entry_id = :entry_id
                  WHERE media_entry_id = :old_entry_id
                    AND NOT EXISTS (SELECT 1 FROM mediamanager_entries x
                                     WHERE x.media_entry_id = :entry_id AND x.connection_id = mediamanager_entries.connection_id)',
                [':entry_id' => [$entryId, SQLITE3_INTEGER], ':old_entry_id' => [$oldEntryId, SQLITE3_INTEGER]],
                'move song manager rows',
                LogCategory::forClass(self::class),
            );
            if ($moved->isFailure()) {
                return false;
            }
        }

        return true;
    }

    /**
     * The distinct canonical title ids of the given live files that carry a mediainfo_music_tags row,
     * which is the set whose canonical columns re-merge after a tag refresh. A tags-only album
     * has no Servarr or Plex sync to trigger its merge, so the scan-enrichment step feeds this
     * into MetadataMergeService::mergeTitles(). It is empty for non-music files.
     *
     * @param list<int> $mediaFileIds
     * @return list<int>
     */
    public function titleIdsForFiles(array $mediaFileIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $mediaFileIds), static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $in = SqlBoundValues::of($ids, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $result = $this->runner->fetchAll(
            'SELECT DISTINCT mi.media_title_id AS title_id
               FROM mediainfo_music_tags mm
               JOIN media_files mf ON mf.id = mm.media_file_id
               JOIN media_items mi ON mi.id = mf.media_item_id
              WHERE mf.deleted_at IS NULL
                AND mm.media_file_id IN (' . $in->sql . ')',
            $in->bindings,
            'titleIdsForFiles',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return [];
        }
        $titleIds = [];
        foreach ($result->getValue() as $row) {
            $titleId = RowCast::int($row['title_id'] ?? null);
            if ($titleId > 0) {
                $titleIds[] = $titleId;
            }
        }

        return $titleIds;
    }

    /**
     * Fills the entry's empty columns from the song's tags, or, when the song just moved onto
     * the entry alone, writes every value its tags hold. Returns whether a column changed, or
     * null when the write failed.
     *
     * @param array{track_title: ?string, mb_recording: ?string, mb_track: ?string, mb_work: ?string, duration: ?float} $song
     */
    private function enrichEntry(int $entryId, array $song, bool $overwrite, string $now): ?bool
    {
        // COALESCE keeps an existing value, so only a NULL column is filled and a NULL bind
        // leaves the column unchanged. The WHERE clause lets the change count say whether a
        // column moved.
        $sql = $overwrite
            ? 'UPDATE media_entries SET
                name = COALESCE(:name, name),
                duration = COALESCE(:duration, duration),
                musicbrainz_recording_id = COALESCE(:mb_recording, musicbrainz_recording_id),
                musicbrainz_track_id = COALESCE(:mb_track, musicbrainz_track_id),
                musicbrainz_work_id = COALESCE(:mb_work, musicbrainz_work_id),
                updated_at = :now
             WHERE id = :entry_id AND (
                    (:name IS NOT NULL AND name IS NOT :name)
                    OR (:duration IS NOT NULL AND duration IS NOT :duration)
                    OR (:mb_recording IS NOT NULL AND musicbrainz_recording_id IS NOT :mb_recording)
                    OR (:mb_track IS NOT NULL AND musicbrainz_track_id IS NOT :mb_track)
                    OR (:mb_work IS NOT NULL AND musicbrainz_work_id IS NOT :mb_work))'
            : 'UPDATE media_entries SET
                name = COALESCE(name, :name),
                duration = COALESCE(NULLIF(duration, 0), :duration),
                musicbrainz_recording_id = COALESCE(musicbrainz_recording_id, :mb_recording),
                musicbrainz_track_id = COALESCE(musicbrainz_track_id, :mb_track),
                musicbrainz_work_id = COALESCE(musicbrainz_work_id, :mb_work),
                updated_at = :now
             WHERE id = :entry_id AND (
                    (name IS NULL AND :name IS NOT NULL)
                    OR ((duration IS NULL OR duration = 0) AND :duration IS NOT NULL)
                    OR (musicbrainz_recording_id IS NULL AND :mb_recording IS NOT NULL)
                    OR (musicbrainz_track_id IS NULL AND :mb_track IS NOT NULL)
                    OR (musicbrainz_work_id IS NULL AND :mb_work IS NOT NULL))';
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            $this->logger->warning('enrichEntry prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return null;
        }
        $this->bindNullableText($stmt, ':name', $song['track_title']);
        if ($song['duration'] === null) {
            $stmt->bindValue(':duration', null, SQLITE3_NULL);
        } else {
            $stmt->bindValue(':duration', $song['duration'], SQLITE3_FLOAT);
        }
        $this->bindNullableText($stmt, ':mb_recording', $song['mb_recording']);
        $this->bindNullableText($stmt, ':mb_track', $song['mb_track']);
        $this->bindNullableText($stmt, ':mb_work', $song['mb_work']);
        $stmt->bindValue(':now', $now, SQLITE3_TEXT);
        $stmt->bindValue(':entry_id', $entryId, SQLITE3_INTEGER);

        $written = $this->runner->executeWrite($stmt, 'enrichEntry', LogCategory::forClass(self::class));
        if ($written === false) {
            return null;
        }
        $written->finalize();

        return $this->db->changes() > 0;
    }

    private function fillVolumeName(int $entryId, string $name, string $now): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE media_volumes SET name = :name, updated_at = :now
              WHERE id = (SELECT media_volume_id FROM media_entries WHERE id = :entry_id) AND name IS NULL',
        );
        if ($stmt === false) {
            $this->logger->warning('fillVolumeName prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return false;
        }
        $stmt->bindValue(':name', $name, SQLITE3_TEXT);
        $stmt->bindValue(':now', $now, SQLITE3_TEXT);
        $stmt->bindValue(':entry_id', $entryId, SQLITE3_INTEGER);

        return $this->runner->executeWrite($stmt, 'fillVolumeName', LogCategory::forClass(self::class)) !== false;
    }

    private function bindNullableText(SqliteStatement $stmt, string $key, ?string $value): void
    {
        if ($value === null) {
            $stmt->bindValue($key, null, SQLITE3_NULL);
            return;
        }
        $stmt->bindValue($key, $value, SQLITE3_TEXT);
    }
}
