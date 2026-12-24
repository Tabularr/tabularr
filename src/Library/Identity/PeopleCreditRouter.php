<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\MediaInfo\Parsing\MultiValueSplitter;

/**
 * Routes the mediainfo people fields into the durable people graph. See
 * docs/METADATA_SOURCES.md "Music tags". It runs after {@see MusicTagIdentityRefiner} has
 * entry-linked the file, so each track's credits land on its own entry. The entry-level
 * roles, which are performer, composer, conductor, lyricist, arranger, producer, mixer and
 * remixer, become `media_entry_people` rows, one per entry, person and role. The album
 * performer becomes a `media_title_people` rollup at the role `performer`.
 *
 * Each value is split on the MusicBrainz separators by {@see MultiValueSplitter}, and a trailing
 * instrument in parentheses is peeled into `credit_detail`. A person is resolved by
 * `musicbrainz_artist_id` when it is known, and the album's artist id attaches to the
 * album-performer person, and otherwise by name, which is the identity rule the Plex people
 * sync uses. {@see PeopleRepository} says how names match. A `people` row is never
 * auto-deleted.
 *
 * The candidate predicate picks only a file whose entry has no credits yet.
 *
 * {@see sweepAll()} is the whole-library sweep for the force-mediainfo phase. It
 * keyset-paginates so a wholly unrouted library never loads every candidate at once, and it
 * never runs at boot, where a sweep over a large library outlives a FrankenPHP worker's boot
 * grace period. The mediainfo scan-enrichment step calls {@see routeForFiles()} for the files it
 * just tagged, and that inline path is what keeps a live library current.
 */
class PeopleCreditRouter
{
    /**
     * The map from a mediainfo_music_tags column to a media_entry_people role_kind. The slugs are
     * music-specific and do not collide with the Plex actor, director, writer and producer
     * roles.
     *
     * @var array<string, string>
     */
    private const array ENTRY_ROLE_COLUMNS = [
        'performer' => 'performer',
        'composer'  => 'composer',
        'conductor' => 'conductor',
        'lyricist'  => 'lyricist',
        'arranger'  => 'arranger',
        'producer'  => 'producer',
        'mixer'     => 'mixer',
        'remixer'   => 'remixer',
    ];

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $runner;
    private readonly int $sweepBatchSize;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaWriteTransaction $mediaWriteTransaction,
        private readonly PeopleRepository $peopleRepository,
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
     * @param (callable(int): void)|null $onProgress See {@see route()}.
     * @return Result<int> number of files whose credits were routed
     */
    public function sweepAll(?callable $onProgress = null): Result
    {
        return $this->route(null, $onProgress);
    }

    /**
     * @param list<int> $mediaFileIds
     * @return Result<int>
     */
    public function routeForFiles(array $mediaFileIds): Result
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $mediaFileIds), static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return Result::successWithInt(0, 'No file IDs to route.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->route($ids);
    }

    /**
     * Selects whole titles before invalid people lose their ids.
     * @param list<int> $invalidPersonIds
     * @return Result<list<int>>
     */
    public function rebuildTitleIds(bool $allMusic, array $invalidPersonIds): Result
    {
        $bindings = [];
        $scope = 'EXISTS (
                SELECT 1 FROM media_items i JOIN media_files f ON f.media_item_id = i.id
                JOIN mediainfo_music_tags mm ON mm.media_file_id = f.id WHERE i.media_title_id = mt.id
             )';
        if (!$allMusic) {
            $scope = "(EXISTS (
                SELECT 1 FROM media_items i JOIN media_files f ON f.media_item_id = i.id
                JOIN mediainfo_music_tags mm ON mm.media_file_id = f.id
                WHERE i.media_title_id = mt.id
                  AND nullif(trim(mm.musicbrainz_album_artist_id), '') IS NOT NULL
                  AND nullif(trim(mm.musicbrainz_artist_id), '') IS NOT NULL
                  AND mm.musicbrainz_album_artist_id <> mm.musicbrainz_artist_id)";
            if ($invalidPersonIds !== []) {
                $allocator = new SqlPlaceholderAllocator();
                $placeholders = [];
                foreach ($invalidPersonIds as $id) {
                    $key = $allocator->next();
                    $placeholders[] = $key;
                    $bindings[$key] = [$id, SQLITE3_INTEGER];
                }
                $in = implode(', ', $placeholders);
                $scope .= ' OR EXISTS (SELECT 1 FROM media_title_people c WHERE c.media_title_id = mt.id AND c.person_id IN (' . $in . '))
                    OR EXISTS (SELECT 1 FROM media_entries e JOIN media_entry_people c ON c.media_entry_id = e.id
                               WHERE e.media_title_id = mt.id AND c.person_id IN (' . $in . '))';
            }
            $scope .= ')';
        }
        $ids = [];
        /* sql-identifier: the scope uses literal predicates and bound person ids */
        $read = $this->runner->fetchUntil(
            'SELECT mt.id FROM media_titles mt WHERE ' . $scope . ' ORDER BY mt.id',
            $bindings,
            'Music credit rebuild scope',
            static function (array $row) use (&$ids): bool {
                $ids[] = RowCast::int($row['id']);
                return true;
            },
            LogCategory::forClass(self::class),
        );
        return $read->isFailure() ? $read : Result::successWithArray($ids);
    }

    /**
     * Rebuilds all tagged files of a title batch atomically, including previously credited entries.
     * An unchanged batch rolls back its provisional writes to preserve row ids and timestamps.
     * @param list<int> $titleIds
     * @return Result<array{titles: int, files: int, before: int, after: int}>
     */
    public function rebuildTitles(array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray(['titles' => 0, 'files' => 0, 'before' => 0, 'after' => 0]);
        }
        $allocator = new SqlPlaceholderAllocator();
        $bindings = [];
        $placeholders = [];
        foreach (array_unique($titleIds) as $id) {
            $key = $allocator->next();
            $placeholders[] = $key;
            $bindings[$key] = [$id, SQLITE3_INTEGER];
        }
        $in = implode(', ', $placeholders);
        $outcome = $this->mediaWriteTransaction->run(function () use ($in, $bindings, $titleIds): Result {
            $before = $this->rebuildCreditSnapshot($in, $bindings);
            if ($before->isFailure()) {
                return $before;
            }
            $savepoint = $this->runner->execute('SAVEPOINT music_credit_rebuild', [], 'Save music credits');
            if ($savepoint->isFailure()) {
                return $savepoint;
            }
            $roles = $this->entryRoleSql();
            /* sql-identifier: title ids are bound and roles come from the router's literal role map */
            $deleted = $this->runner->execute(
                "DELETE FROM media_title_people WHERE media_title_id IN ({$in}) AND role_kind = 'performer'",
                $bindings,
                'Delete album performer credits',
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
            /* sql-identifier: title ids are bound and roles come from the router's literal role map */
            $deletedEntries = $this->runner->execute(
                "DELETE FROM media_entry_people WHERE role_kind IN ({$roles})
                 AND media_entry_id IN (SELECT id FROM media_entries WHERE media_title_id IN ({$in}))",
                $bindings,
                'Delete music entry credits',
            );
            if ($deletedEntries->isFailure()) {
                return $deletedEntries;
            }
            $fileIds = $this->taggedFileIds($in, $bindings);
            if ($fileIds->isFailure()) {
                return $fileIds;
            }
            $now = DbClock::now();
            // A page of files at a time, because one batch of titles can hold thousands of songs.
            foreach (array_chunk($fileIds->getValue(), $this->sweepBatchSize) as $page) {
                $files = $this->taggedFiles($page);
                if ($files->isFailure()) {
                    return $files;
                }
                foreach ($files->getValue() as $file) {
                    $routed = $this->writeFileCredits($file, $now);
                    if ($routed->isFailure()) {
                        return $routed;
                    }
                }
            }
            $after = $this->rebuildCreditSnapshot($in, $bindings);
            if ($after->isFailure()) {
                return $after;
            }
            if ($before->getValue() === $after->getValue()) {
                $restored = $this->runner->execute('ROLLBACK TO music_credit_rebuild', [], 'Keep unchanged music credits');
                if ($restored->isFailure()) {
                    return $restored;
                }
            }
            $released = $this->runner->execute('RELEASE music_credit_rebuild', [], 'Finish music credit rebuild');
            if ($released->isFailure()) {
                return $released;
            }
            return Result::successWithArray([
                'titles' => count($titleIds), 'files' => count($fileIds->getValue()),
                'before' => $before->getValue()['credits'], 'after' => $after->getValue()['credits'],
            ]);
        });
        return $outcome instanceof Result ? $outcome : Result::databaseFailure('Music credit rebuild transaction failed.');
    }

    /** Returns only the roles declared by the router, quoted as SQL literals. */
    private function entryRoleSql(): string
    {
        return "'" . implode("','", array_values(self::ENTRY_ROLE_COLUMNS)) . "'";
    }

    /**
     * The files of these titles that hold music tags, in the order they are credited.
     *
     * @param array<string, array{mixed, int}> $bindings
     * @return Result<list<int>>
     */
    private function taggedFileIds(string $in, array $bindings): Result
    {
        /* sql-identifier: the title IN list contains bound allocator placeholders */
        return $this->runner->fetchColumnList(
            "SELECT /* bulk-read-allow: one number for each tagged file of one batch of titles */ mf.id FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
             JOIN mediainfo_music_tags mm ON mm.media_file_id = mf.id
             WHERE mi.media_title_id IN ({$in}) ORDER BY mf.id",
            $bindings,
            'List the songs of whole music titles',
        );
    }

    /**
     * The tags of a page of files, a row for each entry a file is on, in the order of the page.
     *
     * @param list<int> $fileIds In ascending order.
     * @return Result<list<array<string, mixed>>>
     */
    private function taggedFiles(array $fileIds): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        $bindings = [];
        foreach ($fileIds as $id) {
            $bindings[$allocator->next()] = [$id, SQLITE3_INTEGER];
        }
        $in = implode(', ', array_keys($bindings));

        /* sql-identifier: the file IN list contains bound allocator placeholders */
        return $this->runner->fetchAll(
            "SELECT /* bulk-read-allow: one page of tagged files */ mf.id AS file_id, mi.media_title_id AS title_id, mei.media_entry_id AS entry_id,
                    mm.album_performer, mm.musicbrainz_album_artist_id, mm.performer, mm.composer,
                    mm.conductor, mm.lyricist, mm.arranger, mm.producer, mm.mixer, mm.remixer
             FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id
             JOIN mediainfo_music_tags mm ON mm.media_file_id = mf.id
             LEFT JOIN media_entry_items mei ON mei.media_item_id = mi.id
             WHERE mf.id IN ({$in}) ORDER BY mf.id, mei.media_entry_id",
            $bindings,
            'Read whole music titles',
        );
    }

    /**
     * How many credits these titles have, and a digest of their content and artist ids without the
     * generated ids or timestamps, so two readings compare without either being held. Each row is
     * read and let go, because a batch of titles can have tens of thousands of credits.
     *
     * @param array<string, array{mixed, int}> $bindings
     * @return Result<array{credits: int, digest: string}>
     */
    private function rebuildCreditSnapshot(string $in, array $bindings): Result
    {
        $roles = $this->entryRoleSql();
        $digest = hash_init('xxh128');
        /* sql-identifier: the title IN list is bound and the role list comes from the literal role map */
        $read = $this->runner->fetchUntil(
            "SELECT 'title' AS grain, c.media_title_id AS target, c.person_id, c.role_kind, c.sort_order,
                    c.character_name, c.credit_detail, p.musicbrainz_artist_id
             FROM media_title_people c LEFT JOIN people p ON p.id = c.person_id
             WHERE c.media_title_id IN ({$in}) AND c.role_kind = 'performer'
             UNION ALL
             SELECT 'entry', c.media_entry_id, c.person_id, c.role_kind, c.sort_order,
                    NULL, c.credit_detail, p.musicbrainz_artist_id
             FROM media_entry_people c LEFT JOIN people p ON p.id = c.person_id WHERE c.role_kind IN ({$roles})
               AND c.media_entry_id IN (SELECT id FROM media_entries WHERE media_title_id IN ({$in}))
             ORDER BY grain, target, person_id, role_kind",
            $bindings,
            'Read rebuilt credit content',
            static function (array $row) use ($digest): bool {
                hash_update($digest, serialize($row));

                return true;
            },
        );

        return $read->isFailure() ? $read : Result::successWithArray(['credits' => $read->getValue(), 'digest' => hash_final($digest)]);
    }

    /**
     * @param list<int>|null $mediaFileIds Null asks for a whole-library sweep.
     * @param (callable(int): void)|null $onProgress Called once per batch with the running count
     *        of candidates examined, so a long sweep proves it is alive. There is no total,
     *        because counting the predicate first is a second query and a scan may not add work
     *        to describe itself. See docs/LIBRARY_SCAN_CONTRACT.md.
     * @return Result<int>
     */
    private function route(?array $mediaFileIds, ?callable $onProgress = null): Result
    {
        $now = DbClock::now();
        $routed = 0;
        $afterFileId = 0;
        $examined = 0;

        // It keyset-paginates by media_files.id, so a whole-library sweep never holds more than
        // one bounded batch in memory. A routed file drops out of the no-credits-yet predicate
        // and a skipped file falls behind the advancing cursor, so the loop always terminates.
        while (true) {
            $candidatesResult = $this->findCandidates($mediaFileIds, $afterFileId, $this->sweepBatchSize);
            if ($candidatesResult->isFailure()) {
                return $candidatesResult;
            }
            $candidates = $candidatesResult->getValue();
            if ($candidates === []) {
                break;
            }

            foreach ($candidates as $candidate) {
                $fileId = RowCast::int($candidate['file_id'] ?? null);
                if ($fileId > $afterFileId) {
                    $afterFileId = $fileId;
                }

                $result = $this->routeFile($candidate, $now);
                if ($result->isFailure()) {
                    $this->logger->warning('Route failed for file ' . $fileId . ': ' . $result->getMessage(), LogCategory::forClass(self::class));
                    continue;
                }
                $routed += $result->getValue();
            }

            $examined += count($candidates);
            if ($onProgress !== null) {
                $onProgress($examined);
            }

            if (count($candidates) < $this->sweepBatchSize) {
                break;
            }
        }

        if ($routed > 0) {
            $this->logger->verbose('Routed credits for ' . CountFormatter::withNoun($routed, 'track', 'tracks') . '.', LogCategory::forClass(self::class));
        }

        return Result::successWithInt($routed, 'Routing complete.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Live album files carrying people tags that hold a track with no credits yet, each with those
     * tracks in `entry_ids`, because a file of a whole album holds every track of it.
     *
     * It returns at most $limit rows, ordered by media_files.id and starting strictly after
     * $afterFileId, so {@see route()} keyset-paginates the whole-library sweep without
     * materializing every candidate at once. media_file_id is UNIQUE in mediainfo_music_tags, so mf.id
     * is a unique cursor.
     *
     * @param list<int>|null $mediaFileIds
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
            $placeholders = [];
            foreach ($mediaFileIds as $index => $id) {
                $key = ':id' . $index;
                $placeholders[] = $key;
                $params[$key] = [$id, SQLITE3_INTEGER];
            }
            $idFilter = ' AND mf.id IN (' . implode(', ', $placeholders) . ')';
        }

        $peoplePresent = 'mm.album_performer IS NOT NULL';
        foreach (array_keys(self::ENTRY_ROLE_COLUMNS) as $column) {
            $peoplePresent .= " OR mm.{$column} IS NOT NULL";
        }

        $sql
            = 'SELECT mf.id AS file_id, mi.media_title_id AS title_id,
                    (SELECT json_group_array(u.media_entry_id) FROM (SELECT mei.media_entry_id FROM media_entry_items mei
                      WHERE mei.media_item_id = mf.media_item_id
                        AND NOT EXISTS (SELECT 1 FROM media_entry_people mep WHERE mep.media_entry_id = mei.media_entry_id)
                      ORDER BY mei.position) u) AS entry_ids,
                    mm.album_performer, mm.musicbrainz_album_artist_id,
                    mm.performer, mm.composer, mm.conductor, mm.lyricist,
                    mm.arranger, mm.producer, mm.mixer, mm.remixer
               FROM mediainfo_music_tags mm
               JOIN media_files mf ON mf.id = mm.media_file_id
               JOIN media_items mi ON mi.id = mf.media_item_id
               JOIN media_titles mt ON mt.id = mi.media_title_id
              WHERE mf.deleted_at IS NULL
                AND mf.id > :after_file_id
                AND mt.kind = :title_kind
                AND (' . $peoplePresent . ')' . $idFilter . '
                AND EXISTS (
                    SELECT 1 FROM media_entry_items mei
                     WHERE mei.media_item_id = mf.media_item_id
                       AND NOT EXISTS (SELECT 1 FROM media_entry_people mep WHERE mep.media_entry_id = mei.media_entry_id)
                )
              ORDER BY mf.id
              LIMIT :batch_limit';

        /* sql-identifier: the scope is a literal predicate built above, with every value bound */
        return $this->runner->fetchAll($sql, $params, 'candidates', LogCategory::forClass(self::class));
    }

    /**
     * Credits each track of the file that has no credits yet, in one transaction.
     *
     * @param array<string, mixed> $candidate
     * @return Result<int> 1 when any credit was written, otherwise 0.
     */
    private function routeFile(array $candidate, string $now): Result
    {
        $entryIds = array_map(RowCast::int(...), array_values(Json::decodeArrayOrEmpty(RowCast::string($candidate['entry_ids'] ?? null))));
        $outcome = $this->mediaWriteTransaction->run(function () use ($candidate, $entryIds, $now): Result {
            $written = Result::successWithInt(0);
            foreach ($entryIds as $entryId) {
                $written = $this->writeFileCredits(['entry_id' => $entryId] + $candidate, $now);
                if ($written->isFailure()) {
                    return $written;
                }
            }

            return $written;
        });
        return $outcome instanceof Result ? $outcome : Result::databaseFailure('transaction failed.');
    }

    /**
     * Writes one tagged file inside the caller's media write transaction.
     * @param array<string, mixed> $candidate
     * @return Result<int>
     */
    private function writeFileCredits(array $candidate, string $now): Result
    {
        $entryId = RowCast::int($candidate['entry_id'] ?? null);
        $titleId = RowCast::int($candidate['title_id'] ?? null);
        if ($titleId < 1) {
            return Result::successWithInt(0);
        }
        $albumArtistMbId = RowCast::nullableString($candidate['musicbrainz_album_artist_id'] ?? null);
        $albumPerformer = RowCast::nullableString($candidate['album_performer'] ?? null);
        $albumCredits = MultiValueSplitter::splitWithCredits($albumPerformer ?? '');
        $albumArtistIds = MultiValueSplitter::split($albumArtistMbId ?? '');
        $albumArtists = [];
        foreach ($albumCredits as $index => $credit) {
            $albumArtists[] = [
                'name' => $credit['name'],
                'musicbrainz_artist_id' => count($albumCredits) === count($albumArtistIds) ? $albumArtistIds[$index] : null,
            ];
        }

        // The album performers become the title-level 'performer' rollup, carrying the
        // paired album artist MusicBrainz id when the name and id counts match.
        foreach ($albumArtists as $artist) {
            $personId = $this->peopleRepository->findOrCreateByMusicBrainzIdOrName($artist['name'], $artist['musicbrainz_artist_id'], $now);
            if ($personId < 1) {
                return Result::databaseFailure('Album artist resolution failed.');
            }
            if (!$this->peopleRepository->upsertTitleCredit($titleId, $personId, 'performer', $now)) {
                return Result::databaseFailure('title performer write failed.')->withCategory(LogCategory::forClass(self::class));
            }
        }

        if ($entryId < 1) {
            return Result::successWithInt(1);
        }

        // The entry-level roles become per-track credits carrying credit_detail.
        $sort = 0;
        foreach (self::ENTRY_ROLE_COLUMNS as $column => $role) {
            $raw = RowCast::nullableString($candidate[$column] ?? null);
            if ($raw === null) {
                continue;
            }
            foreach (MultiValueSplitter::splitWithCredits($raw) as $credit) {
                // The album artist's MusicBrainz id attaches only to a performer whose name
                // is the album artist, never to a session musician who performs on it.
                $mbId = null;
                if ($role === 'performer') {
                    foreach ($albumArtists as $artist) {
                        if ($this->namesEqual($credit['name'], $artist['name'])) {
                            $mbId = $artist['musicbrainz_artist_id'];
                            break;
                        }
                    }
                }
                $personId = $this->peopleRepository->findOrCreateByMusicBrainzIdOrName($credit['name'], $mbId, $now);
                if ($personId < 1) {
                    return Result::databaseFailure('Entry artist resolution failed.');
                }
                if (!$this->peopleRepository->upsertEntryCredit($entryId, $personId, $role, $credit['credit_detail'], $sort, $now)) {
                    return Result::databaseFailure('entry credit write failed.')->withCategory(LogCategory::forClass(self::class));
                }
                $sort++;
            }
        }

        return Result::successWithInt(1);
    }

    private function namesEqual(string $a, string $b): bool
    {
        return mb_strtolower(trim($a)) === mb_strtolower(trim($b));
    }
}
