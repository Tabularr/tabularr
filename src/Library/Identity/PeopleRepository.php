<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundList;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteBinder;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\MediaInfo\Parsing\MultiValueSplitter;

/**
 * Owns every write to `people` and its two credit tables, `media_title_people` and
 * `media_entry_people`. The Plex sync resolves a person by Plex key and then by name, and
 * {@see PeopleCreditRouter} by MusicBrainz artist id and then by name. Every name lookup
 * ignores ASCII case through `idx_people_name_nocase` and prefers the exact spelling. People
 * rows are deleted by the user-confirmed purge, through {@see deleteUnreferencedPeople()}, and
 * a person only a metadata provider named goes with that provider's expired or replaced
 * credits. A person only a media server item that matched another work named goes with its
 * cast, through {@see deleteUncreditedPeople()}. An NFO file's credits fill a title or an episode that
 * has no other, and every other source replaces them. Prune History and Logs deletes a person no credit
 * names once its row has gone a day unchanged, through {@see deleteUnlinkedPeopleOlderThan()}.
 *
 * @phpstan-type NfoCredit array{name: string, role_kind: string, character_name: string|null, job: string|null}
 */
// Not final: LibraryDataPurgerTest and the scanner tests double it.
class PeopleRepository
{
    /** The `provider_connection_id` of a credit an NFO file gave, which no connection has. */
    private const int NFO_CREDIT = 0;

    /**
     * The key a title's credit is unique on, as the conflict target of an insert names it: a person
     * in a role, once from the sources that are no metadata provider and once from each provider
     * connection, so TheTVDB's cast and TMDB's are stored side by side, and a provider's cast beside
     * the cast of a media server that is off. It spells the expression of
     * `idx_media_title_people_source_credit` in CurrentSchema, which SQLite requires of a conflict
     * target, so an insert fails loudly if the two part.
     */
    private const string CREDIT_CONFLICT = 'ON CONFLICT(media_title_id, person_id, role_kind, IFNULL(provider_connection_id, 0))';

    /**
     * The credits of a title a provider connection's answer replaces: the connection's own, and an
     * NFO file's, which every other source replaces. Another provider's cast is never among them, so
     * TheTVDB's pass and TMDB's pass each keep the other's. The `+` keeps the planner on the seek by
     * title, for the reason {@see NFO_TITLE_CREDITS_DELETE_SQL} gives.
     */
    private const string OWN_PROVIDER_CREDITS = '+provider_connection_id IN (:connection, ' . self::NFO_CREDIT . ')';

    /**
     * The person lookup by name. `name = :name COLLATE NOCASE` seeks `idx_people_name_nocase`,
     * where a plain `name = :name` compares with BINARY and scans every row of `people`.
     */
    private const string NAME_LOOKUP_SQL = 'SELECT id, musicbrainz_artist_id, mediaserver_person_key, photo_url, updated_at FROM people
        WHERE name = :name COLLATE NOCASE
        ORDER BY name = :name DESC, id';

    /**
     * The guard on deleting a person a metadata provider credit named: nothing else credits
     * them, and no Plex key or MusicBrainz id marks them as another source's.
     */
    private const string PROVIDER_ONLY_PERSON = 'mediaserver_person_key IS NULL AND musicbrainz_artist_id IS NULL
        AND NOT EXISTS (SELECT 1 FROM media_title_people mtp WHERE mtp.person_id = people.id)
        AND NOT EXISTS (SELECT 1 FROM media_entry_people mep WHERE mep.person_id = people.id)';

    /** The name lookup limited to rows no Plex key has claimed, for a person who has a key. */
    private const string KEYLESS_NAME_LOOKUP_SQL = 'SELECT id, mediaserver_person_key, photo_url, updated_at FROM people
        WHERE name = :name COLLATE NOCASE AND mediaserver_person_key IS NULL
        ORDER BY name = :name DESC, id';

    /** The name lookup limited to rows no MusicBrainz ID claims, for an artist with an ID. */
    private const string MBIDLESS_NAME_LOOKUP_SQL = 'SELECT id, musicbrainz_artist_id FROM people
        WHERE name = :name COLLATE NOCASE AND musicbrainz_artist_id IS NULL
        ORDER BY name = :name DESC, id';

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactionRunner;

    public function __construct(
        MainDatabase                     $mainDatabase,
        SqliteRunnerFactory              $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
        $this->transactionRunner = $sqliteRunnerFactory->createTransactionRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Finds joined ids and album conflicts whose single ids pair only with other names.
     * Deleted files remain evidence. Conflicting tags that also support the person's name keep the id.
     * @return Result<list<int>>
     */
    public function invalidMusicBrainzPeople(): Result
    {
        /** @var array<string, array<int, string>> $people */
        $people = [];
        $joined = [];
        $read = $this->runner->fetchUntil(
            'SELECT id, name, musicbrainz_artist_id FROM people WHERE musicbrainz_artist_id IS NOT NULL',
            [],
            'Read music identities',
            static function (array $row) use (&$people, &$joined): bool {
                $id = RowCast::int($row['id']);
                $stored = RowCast::string($row['musicbrainz_artist_id']);
                if (count(MultiValueSplitter::split($stored)) > 1) {
                    $joined[] = $id;
                } else {
                    $people[$stored][$id] = mb_strtolower(trim(RowCast::string($row['name'])));
                }
                return true;
            },
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        /** @var array<string, array<string, true>> $pairedNames */
        $pairedNames = [];
        /** @var array<int, array<int, true>> $conflictTitles */
        $conflictTitles = [];
        $tags = $this->runner->fetchUntil(
            'SELECT mm.album_performer, mm.musicbrainz_album_artist_id, mm.performer, mm.musicbrainz_artist_id,
                    i.media_title_id
             FROM mediainfo_music_tags mm JOIN media_files f ON f.id = mm.media_file_id
             LEFT JOIN media_items i ON i.id = f.media_item_id',
            [],
            'Read paired artist evidence',
            static function (array $row) use ($people, &$pairedNames, &$conflictTitles): bool {
                foreach (['album_performer' => 'musicbrainz_album_artist_id', 'performer' => 'musicbrainz_artist_id'] as $nameColumn => $idColumn) {
                    $names = MultiValueSplitter::splitWithCredits(RowCast::string($row[$nameColumn]));
                    $ids = MultiValueSplitter::split(RowCast::string($row[$idColumn]));
                    if (count($names) !== count($ids)) {
                        continue;
                    }
                    foreach ($ids as $index => $artistId) {
                        $name = mb_strtolower(trim($names[$index]['name']));
                        if (isset($people[$artistId])) {
                            $pairedNames[$artistId][$name] = true;
                        }
                        $trackId = RowCast::string($row['musicbrainz_artist_id']);
                        if ($nameColumn === 'album_performer' && $artistId !== $trackId) {
                            foreach ($people[$trackId] ?? [] as $personId => $personName) {
                                if ($personName === $name) {
                                    $conflictTitles[$personId][RowCast::int($row['media_title_id'])] = true;
                                }
                            }
                        }
                    }
                }
                return true;
            },
            LogCategory::forClass(self::class),
        );
        if ($tags->isFailure()) {
            return $tags;
        }
        foreach ($people as $artistId => $names) {
            foreach ($names as $personId => $name) {
                if (isset($pairedNames[$artistId]) && !isset($pairedNames[$artistId][$name])) {
                    foreach (array_keys($conflictTitles[$personId] ?? []) as $titleId) {
                        $linked = $this->runner->exists(
                            "SELECT 1 FROM media_title_people WHERE person_id = :person AND media_title_id = :title AND role_kind = 'performer'",
                            [':person' => [$personId, SQLITE3_INTEGER], ':title' => [$titleId, SQLITE3_INTEGER]],
                            'Confirm album artist conflict',
                        );
                        if ($linked->isFailure()) {
                            return $linked;
                        }
                        if ($linked->getValue()) {
                            $joined[] = $personId;
                            break;
                        }
                    }
                }
            }
        }
        sort($joined);
        return Result::successWithArray($joined);
    }

    /**
     * Clears the proven invalid ids without removing durable people or their other metadata.
     * @param list<int> $personIds
     * @return Result<int>
     */
    public function clearMusicBrainzIds(array $personIds): Result
    {
        if ($personIds === []) {
            return Result::successWithInt(0);
        }
        $allocator = new SqlPlaceholderAllocator();
        $bindings = [':now' => [DbClock::now(), SQLITE3_TEXT]];
        $placeholders = [];
        foreach ($personIds as $id) {
            $key = $allocator->next();
            $placeholders[] = $key;
            $bindings[$key] = [$id, SQLITE3_INTEGER];
        }
        /* sql-identifier: the IN list contains allocator placeholders and every id is bound */
        return $this->runner->execute(
            'UPDATE people SET musicbrainz_artist_id = NULL, updated_at = :now
             WHERE musicbrainz_artist_id IS NOT NULL AND id IN (' . implode(', ', $placeholders) . ')',
            $bindings,
            'Clear invalid artist ids',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Resolves a person by `musicbrainz_artist_id` when one is given, then by name, creating
     * one when neither matches. A given id that lands on a name-matched person who lacks one
     * is filled in rather than overwritten. Returns 0 for a blank name or a failed write.
     *
     * The name match ignores ASCII case, as SQLite's NOCASE does, so it seeks
     * `idx_people_name_nocase` rather than scanning `people`. Two artists whose names differ
     * only by case keep separate rows when their MusicBrainz ids differ, so among several
     * matches the exact spelling wins, and then the lowest id. With an id given, the name
     * match only adopts a row that has none, so two artists who share a name exactly also
     * stay apart.
     */
    public function findOrCreateByMusicBrainzIdOrName(string $name, ?string $mbArtistId, string $now): int
    {
        $name = trim($name);
        if ($name === '') {
            return 0;
        }

        if ($mbArtistId !== null) {
            $byMb = $this->runner->fetchOne(
                'SELECT id FROM people WHERE musicbrainz_artist_id = :mb',
                [':mb' => [$mbArtistId, SQLITE3_TEXT]],
                'person by mbid',
                LogCategory::forClass(self::class),
            );
            if ($byMb->isSuccess() && $byMb->getValue() !== null) {
                return RowCast::int($byMb->getValue()['id'] ?? null);
            }
        }

        $byName = $this->runner->fetchOne(
            $mbArtistId !== null ? self::MBIDLESS_NAME_LOOKUP_SQL : self::NAME_LOOKUP_SQL,
            [':name' => [$name, SQLITE3_TEXT]],
            'person by name',
            LogCategory::forClass(self::class),
        );
        if ($byName->isSuccess() && $byName->getValue() !== null) {
            $row = $byName->getValue();
            $personId = RowCast::int($row['id'] ?? null);
            if ($mbArtistId !== null && RowCast::nullableString($row['musicbrainz_artist_id'] ?? null) === null) {
                $upd = $this->db->prepare('UPDATE people SET musicbrainz_artist_id = :mb, updated_at = :now WHERE id = :id');
                if ($upd !== false) {
                    $upd->bindValue(':mb', $mbArtistId, SQLITE3_TEXT);
                    $upd->bindValue(':now', $now, SQLITE3_TEXT);
                    $upd->bindValue(':id', $personId, SQLITE3_INTEGER);
                    $this->runner->executeWrite($upd, 'backfill person mbid', LogCategory::forClass(self::class));
                }
            }
            return $personId;
        }

        $ins = $this->db->prepare(
            'INSERT INTO people (name, musicbrainz_artist_id, created_at, updated_at)
             VALUES (:name, :mb, :now, :now)',
        );
        if ($ins === false) {
            $this->logger->error('person insert prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return 0;
        }
        $ins->bindValue(':name', $name, SQLITE3_TEXT);
        SqliteBinder::bindTextOrNull($ins, ':mb', $mbArtistId);
        $ins->bindValue(':now', $now, SQLITE3_TEXT);
        if ($this->runner->executeWrite($ins, 'person insert', LogCategory::forClass(self::class)) === false) {
            $this->logger->error('Failed person insert: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return 0;
        }

        return (int) $this->db->lastInsertRowID();
    }

    /**
     * Resolves a Plex person by key, then by name, creating the row when neither matches, and
     * records the key and photo Plex sent. Returns 0 for a blank name or a failed write.
     *
     * A key is one person. A name match adopts a row that has no key yet, and a row already
     * holding another key is a different person with the same name, who gets a row of their
     * own, so two actors never trade one photo. An absent photo keeps the stored one.
     *
     * The Plex sync writes the credit after this returns, outside this write, so the row it
     * returns must stay out of the sweep of Prune History and Logs until then. The sweep takes only a
     * person no credit names, so a person holding a credit is never written for that. A row
     * is written when its key or photo changes, or when it holds no credit and is older than
     * half of {@see SettingsRegistry::UNLINKED_PERSON_GRACE_HOURS}. Every write stamps the
     * real clock, so a returned row holds a credit or is at least half the grace from the
     * sweep. A row the sweep deletes between the read and the write changes nothing, and the
     * person is resolved again, which creates them anew.
     */
    public function findOrCreatePlexPerson(string $name, ?string $plexKey, ?string $photoUrl): int
    {
        $name = trim($name);
        if ($name === '') {
            return 0;
        }

        // A second round follows only a row the sweep deleted after the first round read it.
        for ($round = 0; $round < 2; $round++) {
            $row = $this->plexPersonRow($name, $plexKey);
            if ($row === false) {
                return 0;
            }
            if ($row === null) {
                return $this->insertPlexPerson($name, $plexKey, $photoUrl);
            }
            $personId = $this->refreshPlexPerson($row, $plexKey, $photoUrl);
            if ($personId !== null) {
                return $personId;
            }
        }

        return 0;
    }

    /**
     * Resolves the person a Jellyfin or Emby credit names, by name, creating the row when none
     * matches, and records the photo the server sent. Returns 0 for a blank name or a failed write.
     *
     * A Jellyfin or Emby person id names a person on one server only, so the row takes no key, and a
     * person is found by name, the exact spelling first, as a metadata provider's credit finds one.
     * A later Plex credit with a key adopts the row, because a row with no key is no other person's.
     * The photo address names the connection that stored it. It replaces a stored photo only when
     * the row has no Plex key, because a Plex photo comes from the person Plex knows by key, and
     * only when the row has no photo or `$replacesPhoto` allows the stored one to go, which the sync
     * allows for an address of its own connection or of a connection that is not in use. So two
     * servers that both credit a person do not give the row their own address in turns. An absent
     * photo keeps the stored one. The row is stamped as {@see findOrCreatePlexPerson()} stamps it.
     *
     * @param \Closure(string): bool $replacesPhoto
     */
    public function findOrCreateServerPerson(string $name, ?string $photoUrl, \Closure $replacesPhoto): int
    {
        $name = trim($name);
        if ($name === '') {
            return 0;
        }

        for ($round = 0; $round < 2; $round++) {
            $found = $this->runner->fetchOne(self::NAME_LOOKUP_SQL, [':name' => [$name, SQLITE3_TEXT]], 'server person by name', LogCategory::forClass(self::class));
            if ($found->isFailure()) {
                return 0;
            }
            $row = $found->getValue();
            if ($row === null) {
                return $this->insertPlexPerson($name, null, $photoUrl);
            }
            $storedKey = RowCast::nullableString($row['mediaserver_person_key'] ?? null);
            $storedPhoto = RowCast::nullableString($row['photo_url'] ?? null);
            $photo = $storedPhoto;
            if ($photoUrl !== null && $storedKey === null && $photoUrl !== $storedPhoto
                && (trim((string) $storedPhoto) === '' || $replacesPhoto((string) $storedPhoto))) {
                $photo = $photoUrl;
            }
            $personId = $this->refreshPerson($row, $storedKey, $photo);
            if ($personId !== null) {
                return $personId;
            }
        }

        return 0;
    }

    /**
     * The person a Plex credit names, by key and then by name, or null when none matches,
     * or false when a read fails.
     *
     * @return array<string, mixed>|false|null
     */
    private function plexPersonRow(string $name, ?string $plexKey): array|false|null
    {
        if ($plexKey !== null) {
            $byKey = $this->runner->fetchOne(
                'SELECT id, mediaserver_person_key, photo_url, updated_at FROM people WHERE mediaserver_person_key = :key ORDER BY id',
                [':key' => [$plexKey, SQLITE3_TEXT]],
                'person by Plex key',
                LogCategory::forClass(self::class),
            );
            if ($byKey->isFailure()) {
                return false;
            }
            if ($byKey->getValue() !== null) {
                return $byKey->getValue();
            }
        }
        $byName = $this->runner->fetchOne(
            $plexKey !== null ? self::KEYLESS_NAME_LOOKUP_SQL : self::NAME_LOOKUP_SQL,
            [':name' => [$name, SQLITE3_TEXT]],
            'Plex person by name',
            LogCategory::forClass(self::class),
        );

        return $byName->isFailure() ? false : $byName->getValue();
    }

    /**
     * Writes the key and photo Plex sent onto a found person when either differs, and the
     * real clock when the row holds no credit and is older than half the grace. Returns the
     * person's id, 0 on a failed write, or null when the row is gone.
     *
     * @param array<string, mixed> $row
     */
    private function refreshPlexPerson(array $row, ?string $plexKey, ?string $photoUrl): ?int
    {
        $storedKey = RowCast::nullableString($row['mediaserver_person_key'] ?? null);
        $storedPhoto = RowCast::nullableString($row['photo_url'] ?? null);
        // A credit with no key may name someone else, so it never replaces a keyed person's photo.
        $photo = $plexKey === null && $storedKey !== null ? $storedPhoto : ($photoUrl ?? $storedPhoto);

        return $this->refreshPerson($row, $storedKey ?? $plexKey, $photo);
    }

    /**
     * Writes `$key` and `$photo` onto a found person when either differs from the row, and the
     * real clock when the row holds no credit and is older than half the grace. Returns the
     * person's id, 0 on a failed write, or null when the row is gone.
     *
     * @param array<string, mixed> $row
     */
    private function refreshPerson(array $row, ?string $key, ?string $photo): ?int
    {
        $personId = RowCast::int($row['id'] ?? null);
        $storedKey = RowCast::nullableString($row['mediaserver_person_key'] ?? null);
        $storedPhoto = RowCast::nullableString($row['photo_url'] ?? null);
        // The sweep compares the stored string with its cutoff, so this compares the same way.
        $halfGraceAgo = (new \DateTimeImmutable(DbClock::now(), new \DateTimeZone('UTC')))
            ->modify('-' . (SettingsRegistry::UNLINKED_PERSON_GRACE_HOURS * 30) . ' minutes')
            ->format(DbClock::FORMAT);
        $unchanged = $key === $storedKey && $photo === $storedPhoto;
        if ($unchanged && (RowCast::string($row['updated_at'] ?? '') >= $halfGraceAgo || $this->holdsCredit($personId))) {
            return $personId;
        }

        $update = $this->runner->execute(
            'UPDATE people SET mediaserver_person_key = :key, photo_url = :photo, updated_at = :now WHERE id = :id',
            [
                ':key'   => $key === null ? [null, SQLITE3_NULL] : [$key, SQLITE3_TEXT],
                ':photo' => $photo === null ? [null, SQLITE3_NULL] : [$photo, SQLITE3_TEXT],
                ':now'   => [DbClock::now(), SQLITE3_TEXT],
                ':id'    => [$personId, SQLITE3_INTEGER],
            ],
            'update Plex person',
            LogCategory::forClass(self::class),
        );
        if ($update->isFailure()) {
            return 0;
        }

        return $update->getValue() > 0 ? $personId : null;
    }

    /**
     * Whether a credit names the person, which keeps them out of the sweep of Prune History and Logs.
     * A failed read answers false, so the caller stamps the row as it did before.
     */
    private function holdsCredit(int $personId): bool
    {
        $found = $this->runner->exists(
            'SELECT 1 FROM media_title_people WHERE person_id = :id
             UNION ALL SELECT 1 FROM media_entry_people WHERE person_id = :id',
            [':id' => [$personId, SQLITE3_INTEGER]],
            'person holds a credit',
        );

        return $found->isSuccess() && $found->getValue();
    }

    private function insertPlexPerson(string $name, ?string $plexKey, ?string $photoUrl): int
    {
        $insert = $this->db->prepare(
            'INSERT INTO people (name, mediaserver_person_key, photo_url, created_at, updated_at)
             VALUES (:name, :key, :photo, :now, :now)',
        );
        if ($insert === false) {
            $this->logger->error('Plex person insert prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return 0;
        }
        $insert->bindValue(':name', $name, SQLITE3_TEXT);
        SqliteBinder::bindTextOrNull($insert, ':key', $plexKey);
        SqliteBinder::bindTextOrNull($insert, ':photo', $photoUrl);
        $insert->bindValue(':now', DbClock::now(), SQLITE3_TEXT);
        if ($this->runner->executeWrite($insert, 'insert Plex person', LogCategory::forClass(self::class)) === false) {
            return 0;
        }

        return (int) $this->db->lastInsertRowID();
    }

    /**
     * Makes a title's credits Plex's `$links`, writing only the rows that differ: a credit
     * Plex no longer lists is deleted, one whose character or billing moved is updated, and a
     * new one is inserted, all in one transaction. A title whose credits already match is
     * read and never written. The `people` rows stay, and Prune History and Logs deletes one no
     * credit names once it is a day old.
     *
     * Plex outranks a metadata provider, so in a refresh links replace the provider's credits
     * too. Without `$replacesOtherSources`, as in a plain scan, a title that holds a
     * provider's credits keeps them, because a plain scan never replaces a filled cast with
     * another source's. No links keep the provider's credits either way, so a title Plex lists
     * without people keeps the provider's cast. A title whose every Plex item echoes Tabularr keeps
     * them in a refresh too, because Plex then lists the credits Tabularr gave it: an item in a
     * library whose agent holds Tabularr's metadata provider lists the credits the provider sent,
     * and an item Plex read from an NFO file Tabularr wrote lists the NFO's, which held the
     * provider's. Plex's copy in their place would only last until the provider's next pass put
     * them back. See {@see TitleCastEcho::predicate()}.
     *
     * Each credit written names `$serverConnectionId`, the media server connection of the sync, so the
     * credit is left out while that connection is off. A credit another server in use wrote keeps its
     * own, see {@see TitleCreditChanges}.
     *
     * A failure leaves the title's old credits as they were, and its message carries the
     * error SQLite gave, such as a foreign key failure for a person deleted since it was
     * resolved. The caller decides how loudly to report it.
     *
     * @param list<array{person_id: int, role_kind: string, character_name: string|null, sort_order: int}> $links
     * @return Result<int> credits inserted or updated
     */
    public function replaceTitlePeople(int $mediaTitleId, array $links, string $now, bool $replacesOtherSources = true, ?int $serverConnectionId = null): Result
    {
        if ($mediaTitleId < 1) {
            return Result::successWithInt(0, 'No title to credit.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if ($replacesOtherSources) {
            /* sql-identifier: TitleCastEcho builds static SQL over a placeholder and the service catalog */
            $echo = $this->runner->fetchOne(
                'SELECT ' . TitleCastEcho::predicate(':id') . ' AS echo',
                [':id' => [$mediaTitleId, SQLITE3_INTEGER]],
                'title cast repeats what Tabularr gave the server',
                LogCategory::forClass(self::class),
            );
            if ($echo->isFailure()) {
                return $echo;
            }
            $replacesOtherSources = RowCast::int($echo->getValue()['echo'] ?? null) !== 1;
        }

        // The comparison runs outside the transaction, so a title whose credits match takes
        // no write lock. A difference is planned again inside it, against what it then holds.
        $planned = $this->planTitleCredits($mediaTitleId, $links, $replacesOtherSources, $serverConnectionId);
        if ($planned->isFailure()) {
            return $planned;
        }
        if ($planned->getValue() === null || $planned->getValue()->isEmpty()) {
            return Result::successWithInt(0, $planned->getValue() === null ? 'Another source\'s cast kept.' : 'Title people unchanged.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $written = $this->transactionRunner->runImmediate(
            function () use ($mediaTitleId, $links, $replacesOtherSources, $serverConnectionId, $now): int|false {
                $plan = $this->planTitleCredits($mediaTitleId, $links, $replacesOtherSources, $serverConnectionId);

                return $plan->isFailure() ? false : $this->applyTitleCredits($mediaTitleId, $plan->getValue(), $serverConnectionId, $now);
            },
            'replaceTitlePeople',
        );
        if (!is_int($written)) {
            return Result::databaseFailure(sprintf('The people of title %d were not written: %s', $mediaTitleId, $this->db->lastErrorMsg()))
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($written, 'Title people written.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The writes that make a title's stored credits `$links`, or null when the title keeps
     * another source's cast. See {@see TitleCreditChanges::between()}.
     *
     * @param list<array{person_id: int, role_kind: string, character_name: string|null, sort_order: int}> $links
     * @return Result<TitleCreditChanges|null>
     */
    private function planTitleCredits(int $mediaTitleId, array $links, bool $replacesOtherSources, ?int $serverConnectionId): Result
    {
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal column */
        $stored = $this->runner->fetchAll(
            'SELECT id, person_id, role_kind, character_name, sort_order, provider_connection_id, server_connection_id,
                    (server_connection_id IS NOT NULL AND ' . ConnectionInUseSql::predicate('server_connection_id') . ') AS server_in_use
               FROM media_title_people WHERE media_title_id = :id',
            [':id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'stored title credits',
            LogCategory::forClass(self::class),
        );
        if ($stored->isFailure()) {
            return $stored;
        }

        return Result::successWithNullableObject(
            TitleCreditChanges::between(array_map(TitleCreditRow::fromRow(...), $stored->getValue()), $links, $replacesOtherSources, $serverConnectionId),
            TitleCreditChanges::class,
            'Title credits planned.',
            LogLevel::Debug,
        );
    }

    /**
     * Applies planned credit writes inside the caller's transaction, and returns the credits
     * inserted or updated, or false on the first failed statement.
     */
    private function applyTitleCredits(int $mediaTitleId, ?TitleCreditChanges $plan, ?int $serverConnectionId, string $now): int|false
    {
        if ($plan === null) {
            return 0;
        }
        foreach (array_chunk($plan->deletes, 500) as $chunk) {
            $in = SqlFragment::inList('id', $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: the IN list is a SqlFragment run of bound placeholders */
            if ($this->runner->execute('DELETE FROM media_title_people WHERE ' . $in->sql, $in->bindings, 'title credit delete', LogCategory::forClass(self::class))->isFailure()) {
                return false;
            }
        }
        foreach ($plan->updates as $update) {
            $updated = $this->runner->execute(
                'UPDATE media_title_people SET character_name = :character, sort_order = :sort, server_connection_id = :server,
                        provider_connection_id = NULL, provider_person_id = NULL, provider_photo_path = NULL, updated_at = :now
                  WHERE id = :id',
                [
                    ':character' => $update['character_name'] === null ? [null, SQLITE3_NULL] : [$update['character_name'], SQLITE3_TEXT],
                    ':sort'      => [$update['sort_order'], SQLITE3_INTEGER],
                    ':server'    => $update['server_connection_id'] === null ? [null, SQLITE3_NULL] : [$update['server_connection_id'], SQLITE3_INTEGER],
                    ':now'       => [$now, SQLITE3_TEXT],
                    ':id'        => [$update['id'], SQLITE3_INTEGER],
                ],
                'title credit update',
                LogCategory::forClass(self::class),
            );
            if ($updated->isFailure()) {
                return false;
            }
        }
        foreach ($plan->inserts as $link) {
            $inserted = $this->runner->execute(
                'INSERT INTO media_title_people (media_title_id, person_id, role_kind, character_name, sort_order, server_connection_id, created_at, updated_at)
                 VALUES (:title, :person, :role, :character, :sort, :server, :now, :now)',
                [
                    ':title'     => [$mediaTitleId, SQLITE3_INTEGER],
                    ':person'    => [$link['person_id'], SQLITE3_INTEGER],
                    ':role'      => [$link['role_kind'], SQLITE3_TEXT],
                    ':character' => $link['character_name'] === null ? [null, SQLITE3_NULL] : [$link['character_name'], SQLITE3_TEXT],
                    ':sort'      => [$link['sort_order'], SQLITE3_INTEGER],
                    ':server'    => $serverConnectionId === null ? [null, SQLITE3_NULL] : [$serverConnectionId, SQLITE3_INTEGER],
                    ':now'       => [$now, SQLITE3_TEXT],
                ],
                'title credit insert',
                LogCategory::forClass(self::class),
            );
            if ($inserted->isFailure()) {
                return false;
            }
        }

        return count($plan->updates) + count($plan->inserts);
    }

    /**
     * The titles among `$titleIds` holding a credit no metadata provider wrote that counts, which a
     * provider's credits never replace. A cast a server read back from an NFO file Tabularr wrote
     * is none, see {@see TitleCastEcho}, and so is the cast of a media server connection that is
     * off, because the title shows it no more, so the provider's cast is stored beside it and the
     * title shows the provider's while that server is off.
     *
     * @param list<int> $titleIds
     * @return Result<list<int>>
     */
    public function titleIdsWithOtherCredits(array $titleIds): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlBoundList::in('mt.id', $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: the IN list is a SqlFragment run of bound placeholders, and ConnectionInUseSql gives static SQL over a literal alias */
            $ids = $this->runner->fetchColumnList(
                'SELECT mt.id FROM media_titles mt WHERE ' . $in->sql . ' AND EXISTS (
                     SELECT 1 FROM media_title_people mtp
                      WHERE mtp.media_title_id = mt.id AND ' . ConnectionInUseSql::serverCreditCounts('mtp') . ') AND NOT ' . TitleCastEcho::predicate('mt.id'),
                $in->bindings,
                'titles with credits from another source',
                LogCategory::forClass(self::class),
            );
            if ($ids->isFailure()) {
                return $ids;
            }
            array_push($out, ...array_map(RowCast::int(...), $ids->getValue()));
        }

        return Result::successWithArray($out, 'Titles with other credits read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The titles among `$titleIds` that show a credit, from any source, by the rule every read of a
     * title's people follows, {@see ConnectionInUseSql::creditCounts()}. A Jellyfin or Emby plain
     * pass reads the people of the others only, because asking a server for them costs.
     *
     * @param list<int> $titleIds
     * @return Result<list<int>>
     */
    public function titleIdsWithCredits(array $titleIds): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlBoundList::in('mt.id', $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: the IN list is a SqlFragment run of bound placeholders, and ConnectionInUseSql gives static SQL over a literal alias */
            $ids = $this->runner->fetchColumnList(
                'SELECT mt.id FROM media_titles mt WHERE ' . $in->sql . ' AND EXISTS (
                     SELECT 1 FROM media_title_people mtp WHERE mtp.media_title_id = mt.id AND ' . ConnectionInUseSql::creditCounts('mtp') . ')',
                $in->bindings,
                'titles that show a credit',
                LogCategory::forClass(self::class),
            );
            if ($ids->isFailure()) {
                return $ids;
            }
            array_push($out, ...array_map(RowCast::int(...), $ids->getValue()));
        }

        return Result::successWithArray($out, 'Titles with credits read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Replaces one metadata provider connection's credits of a title with its answer, in billing
     * order, and resolves each person by name as the Plex sync does for a credit without a key.
     * Another provider connection's credits stay, so TheTVDB's cast and TMDB's are stored side by
     * side, and {@see ConnectionInUseSql::creditCounts()} shows the cast of the title's main
     * provider. A title that holds a credit from another source that counts takes none and loses the
     * connection's, so a provider never outranks Plex. The cast of a media server connection that is
     * off does not count, so the provider's cast is written beside it and stays stored with it. A
     * person two casts name is then credited once by each. A cast Plex read back from an NFO file
     * Tabularr wrote gives way to it, and so does an NFO file's. An answer without credits takes
     * only its own connection's away. A person only the replaced credits named goes with them. Every
     * write shares one transaction, and a title whose credits already are the answer's, person, role,
     * character, order, and photo, writes nothing, so a second Deep Scan & Update of an unchanged
     * title writes no credit row.
     *
     * @param list<array{name: string, role_kind: string, character_name: string, provider_person_id: string, provider_photo_path: string}> $credits
     * @return Result<int> credits written
     */
    public function replaceProviderTitlePeople(int $mediaTitleId, int $connectionId, array $credits, string $now): Result
    {
        $failure = null;
        $written = $this->transactionRunner->runImmediate(
            function () use ($mediaTitleId, $connectionId, $credits, $now, &$failure): int|false {
                /* sql-identifier: TitleCastEcho builds static SQL over a placeholder and the service catalog */
                $other = $this->runner->fetchOne(
                    'SELECT 1 AS found FROM media_title_people mtp WHERE mtp.media_title_id = :id AND ' . ConnectionInUseSql::serverCreditCounts('mtp') . ' AND NOT ' . TitleCastEcho::predicate(':id'),
                    [':id' => [$mediaTitleId, SQLITE3_INTEGER]],
                    'title credits from another source',
                    LogCategory::forClass(self::class),
                );
                // An answer without credits takes only its own connection's away, so another provider's
                // cast, an NFO file's, and one read back from a file all stay. An answer with credits
                // takes an echoed cast away, but never the cast of a server that is off, which stays
                // beside the provider's.
                $ownOnly = $credits === [] && $other->isSuccess() && $other->getValue() === null;
                if ($credits !== [] && $other->isSuccess() && $other->getValue() === null) {
                    $same = $this->creditsAreTheAnswers($mediaTitleId, $connectionId, $credits);
                    if ($same instanceof Result) {
                        $failure = $same;

                        return false;
                    }
                    if ($same) {
                        return 0;
                    }
                }
                $cleared = $other->isFailure() ? $other : $this->runner->executeReturning(
                    $ownOnly
                        ? 'DELETE FROM media_title_people WHERE media_title_id = :id AND provider_connection_id = :connection RETURNING person_id'
                        : 'DELETE FROM media_title_people WHERE media_title_id = :id AND (' . self::OWN_PROVIDER_CREDITS
                            . ($credits === [] ? '' : ' OR (' . TitleCastEcho::predicate(':id') . ' AND (server_connection_id IS NULL OR ' . ConnectionInUseSql::predicate('server_connection_id') . '))')
                            . ') RETURNING person_id',
                    [':id' => [$mediaTitleId, SQLITE3_INTEGER], ':connection' => [$connectionId, SQLITE3_INTEGER]],
                    'provider title credits delete',
                    LogCategory::forClass(self::class),
                );
                if ($cleared->isFailure()) {
                    $failure = $cleared;

                    return false;
                }
                $replacedPeople = array_map(static fn(array $row): int => RowCast::int($row['person_id'] ?? null), $cleared->getValue());
                if ($other->getValue() !== null) {
                    $people = $this->deleteProviderOnlyPeople($replacedPeople);
                    if ($people->isFailure()) {
                        $failure = $people;

                        return false;
                    }

                    return 0;
                }

                $written = 0;
                $sortByRole = [];
                foreach ($credits as $credit) {
                    $personId = $this->findOrCreateNamedPerson($credit['name'], $now);
                    if ($personId < 1) {
                        $failure = Result::databaseFailure('The person "' . LogText::name($credit['name']) . '" could not be resolved.')->withCategory(LogCategory::forClass(self::class));

                        return false;
                    }
                    $sort = $sortByRole[$credit['role_kind']] ?? 0;
                    $insert = $this->runner->execute(
                        'INSERT INTO media_title_people (media_title_id, person_id, role_kind, character_name, sort_order,
                                created_at, updated_at, provider_connection_id, provider_person_id, provider_photo_path)
                         VALUES (:title, :person, :role, :character, :sort, :now, :now, :connection, :provider_person, :photo)
                         ' . self::CREDIT_CONFLICT . ' DO NOTHING',
                        [
                            ':title'           => [$mediaTitleId, SQLITE3_INTEGER],
                            ':person'          => [$personId, SQLITE3_INTEGER],
                            ':role'            => [$credit['role_kind'], SQLITE3_TEXT],
                            ':character'       => $credit['character_name'] === '' ? [null, SQLITE3_NULL] : [$credit['character_name'], SQLITE3_TEXT],
                            ':sort'            => [$sort, SQLITE3_INTEGER],
                            ':now'             => [$now, SQLITE3_TEXT],
                            ':connection'      => [$connectionId, SQLITE3_INTEGER],
                            ':provider_person' => [$credit['provider_person_id'], SQLITE3_TEXT],
                            ':photo'           => $credit['provider_photo_path'] === '' ? [null, SQLITE3_NULL] : [$credit['provider_photo_path'], SQLITE3_TEXT],
                        ],
                        'provider title credit insert',
                        LogCategory::forClass(self::class),
                    );
                    if ($insert->isFailure()) {
                        $failure = $insert;

                        return false;
                    }
                    $sortByRole[$credit['role_kind']] = $sort + 1;
                    $written++;
                }

                $people = $this->deleteProviderOnlyPeople($replacedPeople);
                if ($people->isFailure()) {
                    $failure = $people;

                    return false;
                }

                return $written;
            },
            'replaceProviderTitlePeople',
        );
        if ($failure instanceof Result) {
            return $failure;
        }
        if (!is_int($written)) {
            return Result::databaseFailure('The metadata provider credits were not written.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($written, 'Metadata provider credits written.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the credits a replace with `$credits` would delete are exactly the ones it would
     * insert: the same people, found by name as {@see findOrCreateNamedPerson()} finds them, in the
     * same roles, characters, order, and photos, all from this connection. Another provider
     * connection's credits are no part of it, because the replace leaves them alone. A name no
     * person holds yet is a change.
     *
     * @param list<array{name: string, role_kind: string, character_name: string, provider_person_id: string, provider_photo_path: string}> $credits
     * @return Result<never>|bool a failure, or the answer
     */
    private function creditsAreTheAnswers(int $mediaTitleId, int $connectionId, array $credits): Result|bool
    {
        $wanted = [];
        $sortByRole = [];
        foreach ($credits as $credit) {
            $name = trim($credit['name']);
            $found = $name === '' ? null : $this->runner->fetchOne(self::NAME_LOOKUP_SQL, [':name' => [$name, SQLITE3_TEXT]], 'person by name', LogCategory::forClass(self::class));
            if ($found !== null && $found->isFailure()) {
                return $found;
            }
            $personId = $found?->getValue() === null ? 0 : RowCast::int($found->getValue()['id'] ?? null);
            if ($personId < 1) {
                return false;
            }
            $sort = $sortByRole[$credit['role_kind']] ?? 0;
            $sortByRole[$credit['role_kind']] = $sort + 1;
            // The insert keeps the first credit of a person in a role and drops the rest.
            $wanted[$personId . '|' . $credit['role_kind']] ??= serialize([
                $personId,
                $credit['role_kind'],
                $credit['character_name'] === '' ? null : $credit['character_name'],
                $sort,
                $connectionId,
                $credit['provider_person_id'],
                $credit['provider_photo_path'] === '' ? null : $credit['provider_photo_path'],
            ]);
        }
        /* sql-identifier: TitleCastEcho and ConnectionInUseSql build static SQL over a placeholder and the service catalog */
        $stored = $this->runner->fetchAll(
            'SELECT person_id, role_kind, character_name, sort_order, provider_connection_id, provider_person_id, provider_photo_path
               FROM media_title_people WHERE media_title_id = :id AND (' . self::OWN_PROVIDER_CREDITS . ' OR (' . TitleCastEcho::predicate(':id')
                . ' AND (server_connection_id IS NULL OR ' . ConnectionInUseSql::predicate('server_connection_id') . ')))',
            [':id' => [$mediaTitleId, SQLITE3_INTEGER], ':connection' => [$connectionId, SQLITE3_INTEGER]],
            'provider title credits compare',
            LogCategory::forClass(self::class),
        );
        if ($stored->isFailure()) {
            return $stored;
        }
        $held = array_map(static fn(array $row): string => serialize([
            RowCast::int($row['person_id'] ?? null),
            RowCast::string($row['role_kind'] ?? null),
            RowCast::nullableString($row['character_name'] ?? null),
            RowCast::int($row['sort_order'] ?? null),
            RowCast::nullableInt($row['provider_connection_id'] ?? null),
            RowCast::nullableString($row['provider_person_id'] ?? null),
            RowCast::nullableString($row['provider_photo_path'] ?? null),
        ]), $stored->getValue());
        $given = array_values($wanted);
        sort($held);
        sort($given);

        return $held === $given;
    }

    /**
     * Whether one metadata provider connection credits anybody of the title.
     *
     * @return Result<bool>
     */
    public function holdsProviderCredits(int $mediaTitleId, int $connectionId): Result
    {
        return $this->runner->exists(
            'SELECT 1 FROM media_title_people WHERE media_title_id = :id AND provider_connection_id = :connection',
            [':id' => [$mediaTitleId, SQLITE3_INTEGER], ':connection' => [$connectionId, SQLITE3_INTEGER]],
            'provider title credits',
        );
    }

    /**
     * Deletes one title's NFO credits and returns their people.
     *
     * The `+` keeps the planner from seeking the provider's index for the source, because that
     * index holds every NFO credit of the library under one value. A first scan has no
     * statistics for this table yet, and the planner then prefers that index and reads every
     * NFO credit stored so far once per title, which took 200 s for 80,000 titles where the
     * seek by title takes under a second.
     */
    private const string NFO_TITLE_CREDITS_DELETE_SQL = 'DELETE FROM media_title_people
          WHERE media_title_id = :id AND +provider_connection_id = ' . self::NFO_CREDIT . ' RETURNING person_id';

    /**
     * Finds the credits one provider connection wrote for one title.
     *
     * The `+` keeps the planner on the seek by title for the reason the NFO delete above gives,
     * because the provider's index holds every credit of one connection under one value, and
     * without statistics the planner would read all of them to find one title's.
     */
    private const string TITLE_PROVIDER_CREDITS_SQL = 'SELECT id, person_id FROM media_title_people
          WHERE media_title_id = :media_title_id AND +provider_connection_id = :connection_id';

    /**
     * Makes a title's NFO credits the ones given, in billing order, and none where another source
     * credits anyone. A person is resolved by name alone, and one only the replaced credits named
     * goes with them. A title whose credits match is not written.
     *
     * @param list<NfoCredit> $credits
     * @return Result<bool> Whether anything changed.
     */
    public function replaceNfoTitlePeople(int $mediaTitleId, array $credits, string $now): Result
    {
        $same = $this->holdsNfoTitlePeople($mediaTitleId, $credits);
        if ($same->isFailure() || $same->getValue()) {
            return $same->isFailure() ? $same : Result::successWithBool(false, 'NFO credits unchanged.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $written = $this->transactionRunner->runSavepoint(function () use ($mediaTitleId, $credits, $now): Result {
            $cleared = $this->runner->executeReturning(
                self::NFO_TITLE_CREDITS_DELETE_SQL,
                [':id' => [$mediaTitleId, SQLITE3_INTEGER]],
                'NFO title credits delete',
                LogCategory::forClass(self::class),
            );
            if ($cleared->isFailure()) {
                return $cleared;
            }
            $other = $this->runner->exists(
                'SELECT 1 FROM media_title_people WHERE media_title_id = :id',
                [':id' => [$mediaTitleId, SQLITE3_INTEGER]],
                'title credits from another source',
            );
            if ($other->isFailure()) {
                return $other;
            }
            $sortByRole = [];
            foreach ($other->getValue() ? [] : $credits as $credit) {
                $personId = $this->findOrCreateNamedPerson($credit['name'], $now);
                if ($personId < 1) {
                    return Result::databaseFailure('The person "' . LogText::name($credit['name']) . '" could not be resolved.')->withCategory(LogCategory::forClass(self::class));
                }
                $sort = $sortByRole[$credit['role_kind']] ?? 0;
                $sortByRole[$credit['role_kind']] = $sort + 1;
                $inserted = $this->runner->execute(
                    'INSERT INTO media_title_people (media_title_id, person_id, role_kind, character_name, credit_detail, sort_order, created_at, updated_at, provider_connection_id)
                     VALUES (:title, :person, :role, :character, :detail, :sort, :now, :now, ' . self::NFO_CREDIT . ')
                     ' . self::CREDIT_CONFLICT . ' DO NOTHING',
                    [
                        ':title'     => [$mediaTitleId, SQLITE3_INTEGER],
                        ':person'    => [$personId, SQLITE3_INTEGER],
                        ':role'      => [$credit['role_kind'], SQLITE3_TEXT],
                        ':character' => $credit['character_name'] === null ? [null, SQLITE3_NULL] : [$credit['character_name'], SQLITE3_TEXT],
                        ':detail'    => $credit['job'] === null ? [null, SQLITE3_NULL] : [$credit['job'], SQLITE3_TEXT],
                        ':sort'      => [$sort, SQLITE3_INTEGER],
                        ':now'       => [$now, SQLITE3_TEXT],
                    ],
                    'NFO title credit insert',
                    LogCategory::forClass(self::class),
                );
                if ($inserted->isFailure()) {
                    return $inserted;
                }
            }
            $people = $this->deleteProviderOnlyPeople(array_map(static fn(array $row): int => RowCast::int($row['person_id'] ?? null), $cleared->getValue()));

            return $people->isFailure() ? $people : Result::successWithBool(true, 'NFO credits replaced.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }, 'replaceNfoTitlePeople');

        return $written;
    }

    /**
     * Whether a title's stored NFO credits are the ones given, or it has none and another source
     * credits it.
     *
     * @param list<NfoCredit> $credits
     * @return Result<bool>
     */
    private function holdsNfoTitlePeople(int $mediaTitleId, array $credits): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT p.name, mtp.role_kind, mtp.character_name, mtp.credit_detail, mtp.provider_connection_id FROM media_title_people mtp
               JOIN people p ON p.id = mtp.person_id WHERE mtp.media_title_id = :id ORDER BY mtp.role_kind, mtp.sort_order, mtp.id',
            [':id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'stored NFO credits',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $held = [];
        $other = false;
        foreach ($rows->getValue() as $row) {
            if (RowCast::nullableInt($row['provider_connection_id'] ?? null) !== self::NFO_CREDIT) {
                $other = true;
                continue;
            }
            $held[] = [
                strtolower(RowCast::string($row['name'] ?? null)),
                RowCast::string($row['role_kind'] ?? null),
                RowCast::nullableString($row['character_name'] ?? null),
                RowCast::nullableString($row['credit_detail'] ?? null),
            ];
        }
        $wanted = $other ? [] : array_map(static fn(array $credit): array => [strtolower($credit['name']), $credit['role_kind'], $credit['character_name'], $credit['job']], $credits);
        usort($wanted, static fn(array $a, array $b): int => $a[1] <=> $b[1]);

        return Result::successWithBool($held === $wanted, 'NFO credits compared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The given episodes whose NFO credits are not the ones given, each with those it should hold, which are
     * none where another source credits anyone. The list is a chunk.
     *
     * @param array<int, list<NfoCredit>> $creditsByEntry
     * @return Result<array<int, list<NfoCredit>>>
     */
    public function changedNfoEntryPeople(array $creditsByEntry): Result
    {
        $held = $this->nfoEntryCredits(array_keys($creditsByEntry));
        if ($held->isFailure()) {
            return $held;
        }
        $changed = [];
        foreach ($creditsByEntry as $entryId => $credits) {
            ['rows' => $rows, 'other' => $other] = $held->getValue()[$entryId] ?? ['rows' => [], 'other' => false];
            $wanted = $other ? [] : $credits;
            if ($rows !== self::entryCreditKeys($wanted)) {
                $changed[$entryId] = $wanted;
            }
        }

        return Result::successWithArray($changed, 'NFO episode credits compared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Makes the NFO credits of each given episode the ones given, in billing order, in one transaction. An
     * actor's character is the credit's detail. A person only the replaced credits named goes with them.
     *
     * @param array<int, list<NfoCredit>> $creditsByEntry
     * @return Result<null>
     */
    public function replaceNfoEntryPeople(array $creditsByEntry, string $now): Result
    {
        return $this->transactionRunner->runSavepoint(function () use ($creditsByEntry, $now): Result {
            $replaced = [];
            foreach (array_chunk(array_keys($creditsByEntry), 500) as $chunk) {
                $in = SqlFragment::inList('media_entry_id', $chunk, new SqlPlaceholderAllocator());
                $cleared = $this->runner->executeReturning(
                    /* sql-identifier: the IN list is a SqlFragment run of bound placeholders */
                    'DELETE FROM media_entry_people WHERE provider_connection_id = ' . self::NFO_CREDIT . ' AND ' . $in->sql . ' RETURNING person_id',
                    $in->bindings,
                    'NFO episode credits delete',
                    LogCategory::forClass(self::class),
                );
                if ($cleared->isFailure()) {
                    return $cleared;
                }
                $replaced = [...$replaced, ...array_map(static fn(array $row): int => RowCast::int($row['person_id'] ?? null), $cleared->getValue())];
            }
            $rows = [];
            $people = [];
            foreach ($creditsByEntry as $entryId => $credits) {
                $sortByRole = [];
                foreach ($credits as $credit) {
                    $personId = $people[$credit['name']] ??= $this->findOrCreateNamedPerson($credit['name'], $now);
                    if ($personId < 1) {
                        return Result::databaseFailure('The person "' . LogText::name($credit['name']) . '" could not be resolved.')->withCategory(LogCategory::forClass(self::class));
                    }
                    $sort = $sortByRole[$credit['role_kind']] ?? 0;
                    $sortByRole[$credit['role_kind']] = $sort + 1;
                    $rows[] = [$entryId, $personId, $credit['role_kind'], $credit['character_name'] ?? $credit['job'], $sort];
                }
            }
            $inserted = $this->insertNfoEntryCredits($rows, $now);
            if ($inserted->isFailure()) {
                return $inserted;
            }
            $gone = $this->deleteProviderOnlyPeople($replaced);

            return $gone->isFailure() ? $gone : Result::success('NFO episode credits replaced.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }, 'replaceNfoEntryPeople');
    }

    /**
     * The NFO credits each episode holds, as {@see entryCreditKeys()}, and whether another source credits it.
     *
     * @param list<int> $entryIds
     * @return Result<array<int, array{rows: list<string>, other: bool}>>
     */
    private function nfoEntryCredits(array $entryIds): Result
    {
        $in = SqlFragment::inList('mep.media_entry_id', $entryIds, new SqlPlaceholderAllocator());
        $held = [];
        $read = $this->runner->fetchUntil(
            /* sql-identifier: the IN list is a SqlFragment run of bound placeholders */
            'SELECT mep.media_entry_id, p.name, mep.role_kind, mep.credit_detail, mep.provider_connection_id FROM media_entry_people mep
               JOIN people p ON p.id = mep.person_id WHERE ' . $in->sql . ' ORDER BY mep.media_entry_id, mep.role_kind, mep.sort_order, mep.id',
            $in->bindings,
            'stored NFO episode credits',
            static function (array $row) use (&$held): bool {
                $entryId = RowCast::int($row['media_entry_id'] ?? null);
                $held[$entryId] ??= ['rows' => [], 'other' => false];
                if (RowCast::nullableInt($row['provider_connection_id'] ?? null) !== self::NFO_CREDIT) {
                    $held[$entryId]['other'] = true;
                } else {
                    $held[$entryId]['rows'][] = self::entryCreditKey(RowCast::string($row['name'] ?? null), RowCast::string($row['role_kind'] ?? null), RowCast::nullableString($row['credit_detail'] ?? null));
                }

                return true;
            },
            LogCategory::forClass(self::class),
        );

        return $read->isFailure() ? $read : Result::successWithArray($held, 'NFO episode credits read.', LogLevel::Debug);
    }

    /**
     * Credits as they are compared, by role and then in billing order.
     *
     * @param list<NfoCredit> $credits
     * @return list<string>
     */
    private static function entryCreditKeys(array $credits): array
    {
        usort($credits, static fn(array $a, array $b): int => $a['role_kind'] <=> $b['role_kind']);

        return array_map(static fn(array $credit): string => self::entryCreditKey($credit['name'], $credit['role_kind'], $credit['character_name'] ?? $credit['job']), $credits);
    }

    private static function entryCreditKey(string $name, string $role, ?string $detail): string
    {
        return $role . "\x1F" . strtolower($name) . "\x1F" . $detail;
    }

    /**
     * @param list<array{0: int, 1: int, 2: string, 3: string|null, 4: int}> $rows entry, person, role, detail, and place
     * @return Result<null>
     */
    private function insertNfoEntryCredits(array $rows, string $now): Result
    {
        foreach (array_chunk($rows, 100) as $chunk) {
            $values = [];
            $bindings = [':now' => [$now, SQLITE3_TEXT]];
            foreach ($chunk as $index => [$entryId, $personId, $role, $detail, $sort]) {
                $values[] = sprintf('(:e%1$d, :p%1$d, :r%1$d, :d%1$d, :s%1$d, :now, :now, %2$d)', $index, self::NFO_CREDIT);
                $bindings += [
                    ':e' . $index => [$entryId, SQLITE3_INTEGER],
                    ':p' . $index => [$personId, SQLITE3_INTEGER],
                    ':r' . $index => [$role, SQLITE3_TEXT],
                    ':d' . $index => [$detail, $detail === null ? SQLITE3_NULL : SQLITE3_TEXT],
                    ':s' . $index => [$sort, SQLITE3_INTEGER],
                ];
            }
            $inserted = $this->runner->execute(
                /* sql-identifier: the VALUES list is placeholders built above */
                'INSERT INTO media_entry_people (media_entry_id, person_id, role_kind, credit_detail, sort_order, created_at, updated_at, provider_connection_id) VALUES '
                . implode(', ', $values) . ' ON CONFLICT(media_entry_id, person_id, role_kind) DO NOTHING',
                $bindings,
                'NFO episode credits insert',
                LogCategory::forClass(self::class),
            );
            if ($inserted->isFailure()) {
                return $inserted;
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * Deletes the people among `$personIds` whom nothing credits and no Plex key or MusicBrainz
     * id marks as another source's, inside the caller's transaction, and returns how many.
     *
     * @param list<int> $personIds
     * @return Result<int>
     */
    private function deleteProviderOnlyPeople(array $personIds): Result
    {
        $deleted = 0;
        foreach (array_chunk(array_values(array_unique($personIds)), 500) as $chunk) {
            $in = SqlFragment::inList('id', $chunk, new SqlPlaceholderAllocator());
            $result = $this->runner->execute(
                /* sql-identifier: the guard is a class constant, the IN list a SqlFragment of bound placeholders */
                'DELETE FROM people WHERE ' . $in->sql . ' AND ' . self::PROVIDER_ONLY_PERSON,
                $in->bindings,
                'replaced provider people delete',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $deleted += $result->getValue();
        }

        return Result::successWithInt($deleted, 'Replaced provider people deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the people among `$personIds` whom no title or track credits, whatever source
     * named them, and returns how many. The caller has just deleted the credits that named
     * them. A Plex walk that resolved one of them before the delete fails its next write of
     * that person and resolves them again.
     *
     * @param list<int> $personIds
     * @return Result<int>
     */
    public function deleteUncreditedPeople(array $personIds): Result
    {
        $deleted = 0;
        foreach (array_chunk(array_values(array_unique($personIds)), 500) as $chunk) {
            $in = SqlFragment::inList('id', $chunk, new SqlPlaceholderAllocator());
            $result = $this->runner->execute(
                /* sql-identifier: the IN list is a SqlFragment of bound placeholders */
                'DELETE FROM people WHERE ' . $in->sql . '
                    AND NOT EXISTS (SELECT 1 FROM media_title_people mtp WHERE mtp.person_id = people.id)
                    AND NOT EXISTS (SELECT 1 FROM media_entry_people mep WHERE mep.person_id = people.id)',
                $in->bindings,
                'deleteUncreditedPeople',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $deleted += $result->getValue();
        }

        return Result::successWithInt($deleted, 'Uncredited people deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes up to `$limit` metadata provider credits that outlived what they rest on: written
     * before `$cutoff`, or for a title whose row from that connection is gone or holds no
     * answer. Then deletes each person those credits named whom nothing else credits, holds a
     * Plex key or a MusicBrainz id for, because only the provider named them.
     *
     * @return Result<array{credits: int, people: int}>
     */
    public function deleteExpiredProviderCredits(string $cutoff, int $limit): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT mtp.id, mtp.person_id FROM media_title_people mtp
              WHERE mtp.provider_connection_id > 0
                AND (mtp.updated_at < :cutoff OR NOT EXISTS (
                     SELECT 1 FROM metadataprovider_titles p
                      WHERE p.media_title_id = mtp.media_title_id AND p.connection_id = mtp.provider_connection_id
                        AND p.fetched_at IS NOT NULL))
              ORDER BY mtp.id LIMIT :limit',
            [':cutoff' => [$cutoff, SQLITE3_TEXT], ':limit' => [$limit, SQLITE3_INTEGER]],
            'expired provider credits',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return $this->deleteProviderCreditRows(
            array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $rows->getValue()),
            array_map(static fn(array $row): int => RowCast::int($row['person_id'] ?? null), $rows->getValue()),
        );
    }

    /**
     * Deletes up to `$limit` credits a metadata provider connection wrote, and the people only
     * those credits named.
     *
     * @return Result<array{credits: int, people: int}>
     */
    public function deleteConnectionProviderCredits(int $connectionId, int $limit): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT id, person_id FROM media_title_people WHERE provider_connection_id = :connection_id ORDER BY id LIMIT :limit',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':limit' => [$limit, SQLITE3_INTEGER]],
            'connection provider credits',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return $this->deleteProviderCreditRows(
            array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $rows->getValue()),
            array_map(static fn(array $row): int => RowCast::int($row['person_id'] ?? null), $rows->getValue()),
        );
    }

    /**
     * Deletes up to `$limit` of the credits of the given roles one metadata provider connection
     * wrote, and the people only those credits named, so a connection that stops keeping Detailed
     * loses its Creator and Host credits and keeps its cast. A caller repeats it until it deletes
     * no credit, as with {@see deleteConnectionProviderCredits()}.
     *
     * @param non-empty-list<string> $roles
     * @return Result<array{credits: int, people: int}>
     */
    public function deleteConnectionProviderRoles(int $connectionId, array $roles, int $limit): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        $in = SqlFragment::inList('role_kind', $roles, $allocator);
        $rows = $this->runner->fetchAll(
            'SELECT id, person_id FROM media_title_people WHERE provider_connection_id = :connection_id AND ' . $in->sql . ' ORDER BY id LIMIT :limit',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':limit' => [$limit, SQLITE3_INTEGER], ...$in->bindings],
            'connection provider roles',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return $this->deleteProviderCreditRows(
            array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $rows->getValue()),
            array_map(static fn(array $row): int => RowCast::int($row['person_id'] ?? null), $rows->getValue()),
        );
    }

    /**
     * Deletes the credits one metadata provider connection wrote for one title, and the people
     * only those credits named, as a person's decision that the provider does not hold the
     * title does.
     *
     * @return Result<array{credits: int, people: int}>
     */
    public function deleteTitleProviderCredits(int $mediaTitleId, int $connectionId): Result
    {
        $rows = $this->runner->fetchAll(
            self::TITLE_PROVIDER_CREDITS_SQL,
            [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'title provider credits',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return $this->deleteProviderCreditRows(
            array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $rows->getValue()),
            array_map(static fn(array $row): int => RowCast::int($row['person_id'] ?? null), $rows->getValue()),
        );
    }

    /**
     * Deletes the credits one metadata provider connection wrote for one title, and the people
     * only those credits named, inside the caller's transaction on the main database, so a
     * failed fetch that clears the title's answer takes its credits in the same write.
     *
     * @return Result<never>|null A failure, or null on success.
     */
    public static function deleteTitleProviderCreditsWithin(SqliteStatementRunner $runner, int $mediaTitleId, int $connectionId): ?Result
    {
        $deleted = $runner->executeReturning(
            'DELETE FROM media_title_people WHERE media_title_id = :media_title_id AND +provider_connection_id = :connection_id RETURNING person_id',
            [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'cleared title provider credits delete',
            LogCategory::forClass(self::class),
        );
        if ($deleted->isFailure()) {
            return $deleted;
        }
        $personIds = array_values(array_unique(array_map(static fn(array $row): int => RowCast::int($row['person_id'] ?? null), $deleted->getValue())));
        foreach (array_chunk($personIds, 500) as $chunk) {
            $in = SqlFragment::inList('id', $chunk, new SqlPlaceholderAllocator());
            $people = $runner->execute(
                /* sql-identifier: the guard is a class constant, the IN list a SqlFragment of bound placeholders */
                'DELETE FROM people WHERE ' . $in->sql . ' AND ' . self::PROVIDER_ONLY_PERSON,
                $in->bindings,
                'cleared title provider people delete',
                LogCategory::forClass(self::class),
            );
            if ($people->isFailure()) {
                return $people;
            }
        }

        return null;
    }

    /**
     * Deletes the given provider credits, then the people among `$personIds` whom nothing else
     * credits and who hold no Plex key or MusicBrainz id, in one transaction.
     *
     * @param list<int> $creditIds
     * @param list<int> $personIds
     * @return Result<array{credits: int, people: int}>
     */
    private function deleteProviderCreditRows(array $creditIds, array $personIds): Result
    {
        if ($creditIds === []) {
            return Result::successWithArray(['credits' => 0, 'people' => 0], 'No provider credits to delete.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // A savepoint, because a connection's type change calls this inside its own transaction.
        return $this->transactionRunner->runSavepoint(
            function () use ($creditIds, $personIds): Result {
                $counts = ['credits' => 0, 'people' => 0];
                foreach ([['media_title_people', 'id', $creditIds, ''], ['people', 'id', array_values(array_unique($personIds)), ' AND ' . self::PROVIDER_ONLY_PERSON]] as [$table, $column, $ids, $guard]) {
                    foreach (array_chunk($ids, 500) as $chunk) {
                        $in = SqlFragment::inList($column, $chunk, new SqlPlaceholderAllocator());
                        $deleted = $this->runner->execute(
                            /* sql-identifier: the table, column and guard are literals in this loop, the IN list a SqlFragment of bound placeholders */
                            'DELETE FROM ' . $table . ' WHERE ' . $in->sql . $guard,
                            $in->bindings,
                            'provider credit cleanup',
                            LogCategory::forClass(self::class),
                        );
                        if ($deleted->isFailure()) {
                            return $deleted;
                        }
                        $counts[$table === 'people' ? 'people' : 'credits'] += $this->db->changes();
                    }
                }

                return Result::successWithArray($counts, 'Provider credits deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            },
            'deleteProviderCreditRows',
        );
    }

    /**
     * Finds a person by name, the exact spelling first, or creates one with the name alone.
     * Returns 0 on a failed read or write.
     */
    private function findOrCreateNamedPerson(string $name, string $now): int
    {
        $name = trim($name);
        if ($name === '') {
            return 0;
        }
        $found = $this->runner->fetchOne(self::NAME_LOOKUP_SQL, [':name' => [$name, SQLITE3_TEXT]], 'person by name', LogCategory::forClass(self::class));
        if ($found->isFailure()) {
            return 0;
        }
        if ($found->getValue() !== null) {
            return RowCast::int($found->getValue()['id'] ?? null);
        }
        $insert = $this->runner->execute(
            'INSERT INTO people (name, created_at, updated_at) VALUES (:name, :now, :now)',
            [':name' => [$name, SQLITE3_TEXT], ':now' => [$now, SQLITE3_TEXT]],
            'insert named person',
            LogCategory::forClass(self::class),
        );

        return $insert->isFailure() ? 0 : (int) $this->db->lastInsertRowID();
    }

    /**
     * Inserts one title-level credit without deleting any other, so a credit the router
     * writes coexists with the people the Plex sync writes for the same title. A credit the
     * title holds already is left as it is. It opens no transaction, so the caller's
     * transaction covers it.
     */
    public function upsertTitleCredit(int $titleId, int $personId, string $role, string $now): bool
    {
        $stmt = $this->db->prepare(
            'INSERT INTO media_title_people (media_title_id, person_id, role_kind, character_name, sort_order, created_at, updated_at)
             VALUES (:title, :person, :role, NULL, 0, :now, :now)
             ' . self::CREDIT_CONFLICT . ' DO NOTHING',
        );
        if ($stmt === false) {
            $this->logger->warning('title person prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return false;
        }
        $stmt->bindValue(':title', $titleId, SQLITE3_INTEGER);
        $stmt->bindValue(':person', $personId, SQLITE3_INTEGER);
        $stmt->bindValue(':role', $role, SQLITE3_TEXT);
        $stmt->bindValue(':now', $now, SQLITE3_TEXT);

        return $this->runner->executeWrite($stmt, 'title person', LogCategory::forClass(self::class)) !== false;
    }

    /**
     * Upserts one entry-level credit with its `credit_detail`, writing an existing one only
     * when its detail or billing differs. It opens no transaction, so the caller's
     * transaction covers it.
     */
    public function upsertEntryCredit(int $entryId, int $personId, string $role, ?string $creditDetail, int $sort, string $now): bool
    {
        $stmt = $this->db->prepare(
            'INSERT INTO media_entry_people (media_entry_id, person_id, role_kind, credit_detail, sort_order, created_at, updated_at)
             VALUES (:entry, :person, :role, :detail, :sort, :now, :now)
             ON CONFLICT(media_entry_id, person_id, role_kind) DO UPDATE SET
                credit_detail = excluded.credit_detail, sort_order = excluded.sort_order, updated_at = excluded.updated_at
              WHERE credit_detail IS NOT excluded.credit_detail OR sort_order IS NOT excluded.sort_order',
        );
        if ($stmt === false) {
            $this->logger->warning('entry person prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return false;
        }
        $stmt->bindValue(':entry', $entryId, SQLITE3_INTEGER);
        $stmt->bindValue(':person', $personId, SQLITE3_INTEGER);
        $stmt->bindValue(':role', $role, SQLITE3_TEXT);
        SqliteBinder::bindTextOrNull($stmt, ':detail', $creditDetail);
        $stmt->bindValue(':sort', $sort, SQLITE3_INTEGER);
        $stmt->bindValue(':now', $now, SQLITE3_TEXT);

        return $this->runner->executeWrite($stmt, 'entry person', LogCategory::forClass(self::class)) !== false;
    }

    /**
     * Deletes `people` rows that no longer hold a single credit.
     *
     * `people` is a shared vocabulary keyed by MusicBrainz id or by name, and no sync
     * deletes from it, because a person outlives any one title so the next scan re-attaches
     * credits without re-resolving identity. The user-confirmed purge is the one exception, for
     * the reason it is the exception for identity rows: it is the restart-from-scratch action,
     * and a person whose every credit has just been purged is scanned data with nothing left
     * pointing at it. On a real library that is the difference between an emptied database and
     * one still carrying six figures of dead rows.
     *
     * It cannot be scoped, because a person spans titles, so whether every credit is gone is the
     * only meaningful test. It is self-limiting, because a single surviving `media_title_people`
     * or `media_entry_people` row anywhere keeps the person. Both `person_id` columns are
     * indexed, so this stays a pair of index probes per row rather than a scan.
     *
     * `fts5_search_people` is external-content over this table with an `AFTER DELETE` trigger, so
     * the search index follows automatically and is not hand-maintained here. It opens no
     * transaction, so the purge's transaction covers it.
     *
     * @return Result<int>  Rows-affected count.
     */
    public function deleteUnreferencedPeople(): Result
    {
        $sql = 'DELETE FROM people
                 WHERE NOT EXISTS (SELECT 1 FROM media_title_people mtp WHERE mtp.person_id = people.id)
                   AND NOT EXISTS (SELECT 1 FROM media_entry_people mep WHERE mep.person_id = people.id)';
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return Result::databaseFailure(sprintf(
                'deleteUnreferencedPeople prepare failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }
        if ($stmt->execute() === false) {
            return Result::databaseFailure(sprintf(
                'deleteUnreferencedPeople execute failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }
        $total = $this->db->changes();

        if ($total > 0) {
            $this->logger->debug('Deleted ' . CountFormatter::withNoun($total, 'unreferenced people row', 'unreferenced people rows') . '.', LogCategory::forClass(self::class));
        }

        return Result::successWithInt($total);
    }

    /**
     * Deletes each person no credit names whose row has not changed since `$cutoff`, and
     * returns how many.
     *
     * The Plex sync resolves a person before it writes the credit, and the resolve leaves the
     * row at least half the grace newer than the cutoff, so a person whose credit is on its
     * way stays. The music and metadata provider credits resolve inside the transaction that
     * writes them. One statement checks and deletes under the write lock, so a credit that
     * commits first keeps its person.
     *
     * @return Result<int>
     */
    public function deleteUnlinkedPeopleOlderThan(string $cutoff): Result
    {
        return $this->runner->execute(
            'DELETE FROM people
              WHERE updated_at < :cutoff
                AND NOT EXISTS (SELECT 1 FROM media_title_people mtp WHERE mtp.person_id = people.id)
                AND NOT EXISTS (SELECT 1 FROM media_entry_people mep WHERE mep.person_id = people.id)',
            [':cutoff' => [$cutoff, SQLITE3_TEXT]],
            'deleteUnlinkedPeopleOlderThan',
            LogCategory::forClass(self::class),
        );
    }
}
