<?php

declare(strict_types=1);

namespace App\Library\TitleTags\State;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionInUseSql;
use App\Connections\Registry\ConnectionRole;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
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
use App\Core\Utils\DueTime;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\TitleTags\Remote\HeldTagLink;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\Remote\TitleTagMappingScopeSql;
use App\MediaServer\MediaServerService;

/**
 * The one authority over the sends each link owes, held in `tag_mapping_titles`. See
 * docs/TITLE_TAG_SYNC.md "The comparison and the send".
 *
 * {@see owe()} is the comparison: for each link that sends and each title it reaches, the
 * connection holds the tag if and only if the tag is on for the title. Where what the link last
 * confirmed differs from the state, the link owes the send that ends the difference, and nothing
 * where it does not: an addition while not every item of the title held the tag, a removal while
 * any item did. The rule is the same for every connection, with two holds: an Auto Tagging rule's tag is
 * no reason to send while one of the app's own rules adds the tag, and a Lidarr artist holds a tag
 * while any of its albums is on, so every album of the artist owes the same send. A pair no read
 * answered since the update owes nothing new, so the update starts no sends of its own.
 *
 * A send moves from `waiting` to `sent` when it goes out, and only a read or an answer settles it,
 * through {@see settle()}: confirmed, it is cleared; not confirmed by a fresh read, it waits for
 * another attempt, and after {@see SettingsRegistry::TITLE_TAG_PUSH_MAX_ATTEMPTS} it is refused
 * with one Events warning. A send owed for the same operation keeps its state, so a refused send
 * is not sent again until the state changes.
 */
final class TitleTagSends
{
    /**
     * Whether any album of the artist of the album `i.media_title_id` has the tag of the Lidarr
     * link `m` on, leaving out an album the link is hidden on, because Lidarr tags the artist and
     * holds the tag while any of its albums is on. It finds the other albums of the artist through
     * `idx_mediamanager_titles_artist`, which LidarrArtistIndexPlanTest plans.
     */
    public const string ARTIST_ALBUM_ON = 'EXISTS (SELECT 1 FROM mediamanager_titles own
                         JOIN mediamanager_titles album ON album.connection_id = own.connection_id AND album.artist_remote_id = own.artist_remote_id
                         JOIN media_title_tags album_on ON album_on.media_title_id = album.media_title_id AND album_on.tag_id = m.tag_id
                        WHERE own.connection_id = m.connection_id AND own.media_title_id = i.media_title_id
                          AND NOT EXISTS (SELECT 1 FROM tag_mapping_exclusions hidden
                                           WHERE hidden.mapping_id = m.id AND hidden.media_title_id = album.media_title_id))';

    /** The temporary table of a read's judged pairs, which {@see TitleTagReads} fills. */
    public const string READ_TABLE = 'temp.read_pairs';

    /** The temporary table of a read-back's judged pairs. */
    public const string READ_BACK_TABLE = 'temp.read_back';

    /** The links whose comparison waits while Unlink and Clear sends their removals, for this connection's request alone. */
    private const string CLEARING = 'CREATE TEMP TABLE IF NOT EXISTS clearing_links (mapping_id INTEGER PRIMARY KEY)';

    private const array OWE_SETUP = [
        self::CLEARING,
        'DROP TABLE IF EXISTS temp.owe_pairs',
        'DROP TABLE IF EXISTS temp.owe_result',
        'CREATE TEMP TABLE owe_pairs (media_title_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, PRIMARY KEY (media_title_id, tag_id)) WITHOUT ROWID',
        'CREATE TEMP TABLE owe_result (mapping_id INTEGER NOT NULL, media_title_id INTEGER NOT NULL, operation TEXT, held INTEGER NOT NULL,
            PRIMARY KEY (mapping_id, media_title_id)) WITHOUT ROWID',
    ];

    private const array OWE_TEARDOWN = [
        'DROP TABLE IF EXISTS temp.owe_pairs',
        'DROP TABLE IF EXISTS temp.owe_result',
    ];

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Compares the titles and tags named with what each link that sends confirmed, and writes the
     * sends owed, inside the caller's transaction.
     *
     * @param list<array{0: int, 1: int}> $pairs media_title_id and tag_id
     * @return Result<int> sends written or cleared
     */
    public function owe(array $pairs): Result
    {
        if ($pairs === []) {
            return Result::successWithInt(0, 'Nothing to compare.', LogLevel::Debug);
        }
        $setup = $this->setUp();
        if ($setup->isFailure()) {
            return $setup;
        }
        foreach (array_chunk($pairs, 5000) as $chunk) {
            $json = Json::encodeValue(array_map(static fn(array $pair): array => ['t' => $pair[0], 'g' => $pair[1]], $chunk)) ?? '[]';
            $loaded = $this->runner->execute(
                "INSERT OR IGNORE INTO temp.owe_pairs (media_title_id, tag_id)
                 SELECT json_extract(value, '$.t'), json_extract(value, '$.g') FROM json_each(:pairs)",
                [':pairs' => [$json, SQLITE3_TEXT]],
                'load pairs to compare',
                LogCategory::forClass(self::class),
            );
            if ($loaded->isFailure()) {
                return $loaded;
            }
        }

        return $this->compare(null);
    }

    /**
     * {@see owe()} for the pairs a literal SELECT of a caller's temporary tables names, as
     * `media_title_id, tag_id`, which a read uses for every tag of every title it read.
     *
     * @param literal-string $select
     * @return Result<int>
     */
    public function oweSelected(string $select): Result
    {
        $setup = $this->setUp();
        if ($setup->isFailure()) {
            return $setup;
        }
        /* sql-identifier: the SELECT is a literal of the caller */
        $loaded = $this->runner->execute('INSERT OR IGNORE INTO temp.owe_pairs (media_title_id, tag_id) ' . $select, [], 'load pairs to compare', LogCategory::forClass(self::class));
        if ($loaded->isFailure()) {
            return $loaded;
        }

        return $this->compare(null);
    }

    /**
     * Compares every link of one tag on every title the tag is on for or a link of it confirmed or
     * owes, which a merge does once the merged tag's links have moved to the tag it kept.
     *
     * @return Result<int>
     */
    public function oweTag(int $tagId): Result
    {
        $setup = $this->setUp();
        if ($setup->isFailure()) {
            return $setup;
        }
        $loaded = $this->runner->execute(
            'INSERT OR IGNORE INTO temp.owe_pairs (media_title_id, tag_id)
             SELECT media_title_id, tag_id FROM media_title_tags WHERE tag_id = :tag_id
             UNION
             SELECT r.media_title_id, m.tag_id FROM tag_mapping_titles r JOIN tag_mappings m ON m.id = r.mapping_id WHERE m.tag_id = :tag_id',
            [':tag_id' => [$tagId, SQLITE3_INTEGER]],
            'load the pairs of one tag',
            LogCategory::forClass(self::class),
        );
        if ($loaded->isFailure()) {
            return $loaded;
        }

        return $this->compare(null);
    }

    /**
     * The whole comparison of every link that sends, or of the links of the connections named:
     * each title whose tag is on, each title a connection holds the tag on or held it on before
     * the update, and each send owed.
     *
     * @param list<int>|null $connectionIds
     * @return Result<int> sends written or cleared
     */
    public function oweAll(?array $connectionIds = null): Result
    {
        $setup = $this->setUp();
        if ($setup->isFailure()) {
            return $setup;
        }
        $scope = $connectionIds === null ? '' : ' AND m.connection_id IN (SELECT value FROM json_each(:connections))';
        $bindings = $connectionIds === null ? [] : [':connections' => [Json::encodeValue(array_values($connectionIds)) ?? '[]', SQLITE3_TEXT]];
        /* sql-identifier: the scope is one of two literals */
        $loaded = $this->runner->execute(
            'INSERT OR IGNORE INTO temp.owe_pairs (media_title_id, tag_id)
             SELECT t.media_title_id, t.tag_id FROM media_title_tags t
              WHERE t.tag_id IN (SELECT m.tag_id FROM tag_mappings m WHERE m.enabled = 1' . $scope . ')
             UNION
             SELECT r.media_title_id, m.tag_id FROM tag_mapping_titles r JOIN tag_mappings m ON m.id = r.mapping_id
              WHERE (r.confirmed IS NULL OR r.confirmed IN (1, 2) OR r.send_state IS NOT NULL)' . $scope,
            $bindings,
            'load every pair to compare',
            LogCategory::forClass(self::class),
        );
        if ($loaded->isFailure()) {
            return $loaded;
        }

        return $this->compare($connectionIds);
    }

    /**
     * Settles the sends a read or a read-back judged, which the table `$table` holds with an
     * `action` for each link and title: `applied` clears the send, and `unconfirmed` sends it again
     * after a backoff, or refuses it once its attempts are spent, with one Events warning.
     *
     * @return Result<array{applied: int, unconfirmed: int, refused: int}>
     */
    public function settle(string $table, string $now): Result
    {
        if (!in_array($table, [self::READ_TABLE, self::READ_BACK_TABLE], true)) {
            return Result::invalidArgumentFailure('Unknown table of judged sends.');
        }
        $category = LogCategory::forClass(self::class);
        /* sql-identifier: the table is one of two literal constants of this class */
        $applied = $this->runner->execute(
            "UPDATE tag_mapping_titles
                SET send_operation = NULL, send_state = NULL, attempts = 0, last_error = NULL, available_at = NULL, sent_at = NULL
              WHERE (mapping_id, media_title_id) IN (SELECT mapping_id, media_title_id FROM {$table} WHERE action = 'applied')",
            [],
            'clear confirmed sends',
            $category,
        );
        if ($applied->isFailure()) {
            return $applied;
        }
        /* sql-identifier: the table is one of two literal constants of this class */
        $refusing = $this->runner->fetchAll(
            "SELECT r.mapping_id, r.media_title_id, r.send_operation, c.name AS connection_name, c.type AS connection_type, t.label AS tag_label,
                    COALESCE(mt.title, mt.artist, 'title ' || r.media_title_id) AS title
               FROM tag_mapping_titles r
               JOIN tag_mappings m ON m.id = r.mapping_id
               JOIN connections c ON c.id = m.connection_id
               JOIN tags t ON t.id = m.tag_id
               LEFT JOIN media_titles mt ON mt.id = r.media_title_id
              WHERE (r.mapping_id, r.media_title_id) IN (SELECT mapping_id, media_title_id FROM {$table} WHERE action = 'unconfirmed')
                AND r.attempts >= :max",
            [':max' => [SettingsRegistry::TITLE_TAG_PUSH_MAX_ATTEMPTS, SQLITE3_INTEGER]],
            'sends to refuse',
            $category,
        );
        if ($refusing->isFailure()) {
            return $refusing;
        }
        foreach ($refusing->getValue() as $row) {
            $reason = self::refusalReason(
                RowCast::string($row['connection_name'] ?? null),
                RowCast::string($row['tag_label'] ?? null),
                RowCast::string($row['title'] ?? null),
                RemoteTagOperation::tryFrom(RowCast::string($row['send_operation'] ?? null)) ?? RemoteTagOperation::Add,
                ConnectionRole::forType(RowCast::string($row['connection_type'] ?? null)) === ConnectionRole::MediaServer,
            );
            $refused = $this->runner->execute(
                "UPDATE tag_mapping_titles SET send_state = 'refused', last_error = :reason
                  WHERE mapping_id = :mapping_id AND media_title_id = :title_id",
                [
                    ':reason' => [mb_substr($reason, 0, 500), SQLITE3_TEXT],
                    ':mapping_id' => [RowCast::int($row['mapping_id'] ?? null), SQLITE3_INTEGER],
                    ':title_id' => [RowCast::int($row['media_title_id'] ?? null), SQLITE3_INTEGER],
                ],
                'refuse a send',
                $category,
            );
            if ($refused->isFailure()) {
                return $refused;
            }
            $this->logger->warning($reason, $category);
        }
        /* sql-identifier: the table is one of two literal constants of this class */
        $again = $this->runner->execute(
            "UPDATE tag_mapping_titles
                SET send_state = 'waiting',
                    last_error = :error,
                    available_at = datetime(:now, '+' || (attempts * :backoff) || ' seconds')
              WHERE send_state = 'sent'
                AND (mapping_id, media_title_id) IN (SELECT mapping_id, media_title_id FROM {$table} WHERE action = 'unconfirmed')",
            [
                ':error' => ['The connection did not hold the change when it was read again, so it is sent again.', SQLITE3_TEXT],
                ':now' => [$now, SQLITE3_TEXT],
                ':backoff' => [SettingsRegistry::TITLE_TAG_PUSH_RETRY_SECONDS, SQLITE3_INTEGER],
            ],
            'send again',
            $category,
        );
        if ($again->isFailure()) {
            return $again;
        }

        return Result::successWithArray([
            'applied' => $applied->getValue(),
            'unconfirmed' => $again->getValue(),
            'refused' => count($refusing->getValue()),
        ]);
    }

    /**
     * Sends waiting whose backoff has passed and whose attempts are not spent, the links of
     * `$firstMappingIds` before every other and then by link, so one link's sends go together.
     *
     * @param list<int> $firstMappingIds
     * @return Result<list<array{id: int, mapping_id: int, media_title_id: int, operation: string}>>
     */
    public function claimReady(int $limit, array $firstMappingIds = []): Result
    {
        $first = SqlFragment::inList('mapping_id', $firstMappingIds, new SqlPlaceholderAllocator());
        // A connection that is off sends nothing, so its sends wait untouched, with no attempt
        // spent, and go at the first drain after it is on again.
        /* sql-identifier: a placeholder list from SqlFragment::inList, every value bound, and ConnectionInUseSql's literal test */
        $fetched = $this->runner->fetchAll(
            "SELECT id, mapping_id, media_title_id, send_operation
               FROM tag_mapping_titles
              WHERE send_state = 'waiting' AND "
                . DueTime::condition('COALESCE(available_at, :now)', ':now', SettingsRegistry::TITLE_TAG_PUSH_MAX_ATTEMPTS * SettingsRegistry::TITLE_TAG_PUSH_RETRY_SECONDS)->sql
                . ' AND attempts < :max_attempts
                AND mapping_id IN (SELECT m.id FROM tag_mappings m WHERE ' . ConnectionInUseSql::predicate('m.connection_id') . ')
              ORDER BY CASE WHEN ' . $first->sql . ' THEN 0 ELSE 1 END, mapping_id, send_operation, id
              LIMIT :limit',
            [
                ':now' => [DbClock::now(), SQLITE3_TEXT],
                ':max_attempts' => [SettingsRegistry::TITLE_TAG_PUSH_MAX_ATTEMPTS, SQLITE3_INTEGER],
                ':limit' => [max(1, $limit), SQLITE3_INTEGER],
                ...$first->bindings,
            ],
            'claim waiting sends',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        $out = [];
        foreach ($fetched->getValue() as $row) {
            $out[] = [
                'id' => RowCast::int($row['id'] ?? null),
                'mapping_id' => RowCast::int($row['mapping_id'] ?? null),
                'media_title_id' => RowCast::int($row['media_title_id'] ?? null),
                'operation' => RowCast::string($row['send_operation'] ?? null),
            ];
        }

        return Result::successWithArray($out);
    }

    /**
     * Marks sends that went out and wait to be confirmed, with one attempt more.
     *
     * @param list<int> $ids
     * @return Result<int>
     */
    public function markSent(array $ids): Result
    {
        return $this->byIds(
            $ids,
            "UPDATE tag_mapping_titles SET send_state = 'sent', attempts = attempts + 1, sent_at = :now, last_error = NULL
              WHERE send_state = 'waiting' AND id IN (%s)",
            [':now' => [DbClock::now(), SQLITE3_TEXT]],
            'mark sends sent',
        );
    }

    /**
     * Puts sends that were sent and not confirmed back to wait, so the next drain sends them
     * again; their attempt is counted already.
     *
     * @param list<int> $ids
     * @return Result<int>
     */
    public function sendAgain(array $ids): Result
    {
        return $this->byIds(
            $ids,
            "UPDATE tag_mapping_titles SET send_state = 'waiting', available_at = :now WHERE send_state = 'sent' AND id IN (%s)",
            [':now' => [DbClock::now(), SQLITE3_TEXT]],
            'send again',
        );
    }

    /**
     * Records an attempt that could not be made, and puts the next one off: the delay grows with
     * the attempts, so a connection that is down is tried a few times over half an hour.
     *
     * @param list<int> $ids
     * @return Result<int>
     */
    public function markFailed(array $ids, string $error): Result
    {
        return $this->byIds(
            $ids,
            "UPDATE tag_mapping_titles
                SET send_state = 'waiting', attempts = attempts + 1, last_error = :error,
                    available_at = datetime(:now, '+' || ((attempts + 1) * :backoff) || ' seconds')
              WHERE send_state IN ('waiting', 'sent') AND id IN (%s)",
            [
                ':error' => [mb_substr($error, 0, 500), SQLITE3_TEXT],
                ':now' => [DbClock::now(), SQLITE3_TEXT],
                ':backoff' => [SettingsRegistry::TITLE_TAG_PUSH_RETRY_SECONDS, SQLITE3_INTEGER],
            ],
            'mark sends failed',
        );
    }

    /**
     * Puts sends off for one backoff without counting an attempt, for a connection that is paused,
     * unavailable, or held, with the reason a status line shows.
     *
     * @param list<int> $ids
     * @return Result<int>
     */
    public function postpone(array $ids, string $reason): Result
    {
        return $this->byIds(
            $ids,
            "UPDATE tag_mapping_titles
                SET last_error = :error, available_at = datetime(:now, '+' || :backoff || ' seconds')
              WHERE send_state = 'waiting' AND id IN (%s)",
            [
                ':error' => [mb_substr($reason, 0, 500), SQLITE3_TEXT],
                ':now' => [DbClock::now(), SQLITE3_TEXT],
                ':backoff' => [SettingsRegistry::TITLE_TAG_PUSH_RETRY_SECONDS, SQLITE3_INTEGER],
            ],
            'postpone sends',
        );
    }

    /**
     * Refuses the send one link owes one title, with the reason, which a direct write the app
     * undid does at once, because the person saw the app undo it.
     *
     * @return Result<int>
     */
    public function refusePair(int $mappingId, int $mediaTitleId, string $reason): Result
    {
        return $this->runner->execute(
            "UPDATE tag_mapping_titles SET send_state = 'refused', last_error = :reason
              WHERE mapping_id = :mapping_id AND media_title_id = :title_id AND send_state IN ('waiting', 'sent')",
            [
                ':reason' => [mb_substr($reason, 0, 500), SQLITE3_TEXT],
                ':mapping_id' => [$mappingId, SQLITE3_INTEGER],
                ':title_id' => [$mediaTitleId, SQLITE3_INTEGER],
            ],
            'refuse an undone send',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Marks the waiting send of one link and title as a copy's, which Save does at once when the app
     * answers that it holds the title at another folder, so the inline drain does not send it again.
     *
     * @return Result<int>
     */
    public function copyPair(int $mappingId, int $mediaTitleId, string $reason): Result
    {
        return $this->runner->execute(
            "UPDATE tag_mapping_titles SET send_state = 'copy', last_error = :reason
              WHERE mapping_id = :mapping_id AND media_title_id = :title_id AND send_state IN ('waiting', 'sent')",
            [
                ':reason' => [mb_substr($reason, 0, 500), SQLITE3_TEXT],
                ':mapping_id' => [$mappingId, SQLITE3_INTEGER],
                ':title_id' => [$mediaTitleId, SQLITE3_INTEGER],
            ],
            'mark the send of a copy',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Marks the sends of a copy, a title the app holds at another folder, which sends nothing
     * until the state of the tag changes.
     *
     * @param list<int> $ids
     * @return Result<int>
     */
    public function markCopy(array $ids, string $reason): Result
    {
        return $this->byIds(
            $ids,
            "UPDATE tag_mapping_titles SET send_state = 'copy', last_error = :error WHERE id IN (%s)",
            [':error' => [mb_substr($reason, 0, 500), SQLITE3_TEXT]],
            'mark the sends of a copy',
        );
    }

    /**
     * Clears the sends of a link that no longer sends, such as one that pulls only now. The link
     * keeps what it confirmed.
     *
     * @return Result<int>
     */
    public function clearForMapping(int $mappingId): Result
    {
        return $this->runner->execute(
            'UPDATE tag_mapping_titles
                SET send_operation = NULL, send_state = NULL, attempts = 0, last_error = NULL, available_at = NULL, sent_at = NULL
              WHERE mapping_id = :mapping_id AND send_state IS NOT NULL',
            [':mapping_id' => [$mappingId, SQLITE3_INTEGER]],
            'clear the sends of a link',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Forgets what one link confirmed and owes on one title, which Hide on This Title does, so
     * the pair is neither read nor sent, and Show Here reads it as a first read.
     *
     * @return Result<int>
     */
    public function forgetPair(int $mappingId, int $mediaTitleId): Result
    {
        return $this->runner->execute(
            'DELETE FROM tag_mapping_titles WHERE mapping_id = :mapping_id AND media_title_id = :title_id',
            [':mapping_id' => [$mappingId, SQLITE3_INTEGER], ':title_id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'forget a link record',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Forgets every record of a link, which goes with it.
     *
     * @return Result<int>
     */
    public function forgetMapping(int $mappingId): Result
    {
        return $this->runner->execute(
            'DELETE FROM tag_mapping_titles WHERE mapping_id = :mapping_id',
            [':mapping_id' => [$mappingId, SQLITE3_INTEGER]],
            'forget the records of a link',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Forgets the records of every link of a connection, and the items it answered, when the
     * connection is deleted or changes its type. The titles keep their tags.
     *
     * @return Result<int>
     */
    public function forgetConnection(int $connectionId): Result
    {
        foreach ([
            'DELETE FROM tag_mapping_titles WHERE mapping_id IN (SELECT id FROM tag_mappings WHERE connection_id = :connection_id)',
            'DELETE FROM tag_connection_items WHERE connection_id = :connection_id',
        ] as $sql) {
            /* sql-identifier: both statements are literals of this list */
            $ran = $this->runner->execute($sql, [':connection_id' => [$connectionId, SQLITE3_INTEGER]], 'forget a connection', LogCategory::forClass(self::class));
            if ($ran->isFailure()) {
                return $ran;
            }
        }

        return Result::successWithInt(0, 'The connection’s tag records are forgotten.', LogLevel::Debug);
    }

    /**
     * Owes a removal of the link's tag on every title the connection holds it on, which Unlink and
     * Clear does before the link goes, and which stays owed until a read confirms it.
     *
     * @param list<int> $titleIds
     * @return Result<int>
     */
    public function oweRemovals(int $mappingId, array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithInt(0, 'Nothing to clear.', LogLevel::Debug);
        }

        return $this->runner->execute(
            "INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, confirmed_at, send_operation, send_state, attempts, available_at)
             SELECT :mapping_id, value, 1, NULL, 'remove', 'waiting', 0, :now FROM json_each(:titles) WHERE true
             ON CONFLICT (mapping_id, media_title_id) DO UPDATE SET
                 send_operation = 'remove', send_state = 'waiting', attempts = 0, last_error = NULL,
                 available_at = excluded.available_at, sent_at = NULL",
            [
                ':mapping_id' => [$mappingId, SQLITE3_INTEGER],
                ':titles' => [Json::encodeValue(array_values($titleIds)) ?? '[]', SQLITE3_TEXT],
                ':now' => [DbClock::now(), SQLITE3_TEXT],
            ],
            'owe the removals of a clear',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Keeps the comparison off a link while Unlink and Clear sends its removals in this request,
     * so a read that confirms a removal does not owe the tag back; {@see releaseClearing()} ends it.
     *
     * @return Result<int>
     */
    public function holdForClearing(int $mappingId): Result
    {
        $made = $this->runner->execute(self::CLEARING, [], 'clearing links', LogCategory::forClass(self::class));
        if ($made->isFailure()) {
            return $made;
        }

        return $this->runner->execute(
            'INSERT OR IGNORE INTO temp.clearing_links (mapping_id) VALUES (:mapping_id)',
            [':mapping_id' => [$mappingId, SQLITE3_INTEGER]],
            'hold a link for its clear',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<int> */
    public function releaseClearing(int $mappingId): Result
    {
        $made = $this->runner->execute(self::CLEARING, [], 'clearing links', LogCategory::forClass(self::class));
        if ($made->isFailure()) {
            return $made;
        }

        return $this->runner->execute(
            'DELETE FROM temp.clearing_links WHERE mapping_id = :mapping_id',
            [':mapping_id' => [$mappingId, SQLITE3_INTEGER]],
            'release a link after its clear',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The reason a refused send stores and its Events warning reads, with the usual cause: an auto
     * tagging rule of Sonarr, Radarr, or Lidarr, and for a media server, which has none, a title
     * that moved to another library section there, because a send into the section Tabularr read
     * last is answered and not kept.
     */
    public static function refusalReason(string $connectionName, string $tagLabel, string $titleName, RemoteTagOperation $operation, bool $mediaServer = false): string
    {
        $cause = $mediaServer
            ? 'usually because the title moved to another library section there since Tabularr last read it'
            : ($operation === RemoteTagOperation::Add ? 'usually because an auto tagging rule there removes it' : 'usually because an auto tagging rule there adds it');

        return $operation === RemoteTagOperation::Add
            ? sprintf('%s did not keep tag %s on %s after %d attempts, %s. The tag is not sent again until it changes on this title.', $connectionName, $tagLabel, $titleName, SettingsRegistry::TITLE_TAG_PUSH_MAX_ATTEMPTS, $cause)
            : sprintf('%s kept tag %s on %s after %d attempts to remove it, %s. The removal is not sent again until the tag changes on this title.', $connectionName, $tagLabel, $titleName, SettingsRegistry::TITLE_TAG_PUSH_MAX_ATTEMPTS, $cause);
    }

    /** @return Result<int> */
    private function setUp(): Result
    {
        foreach (self::OWE_SETUP as $sql) {
            /* sql-identifier: every statement is a literal of this class */
            $made = $this->runner->execute($sql, [], 'compare setup', LogCategory::forClass(self::class));
            if ($made->isFailure()) {
                return $made;
            }
        }

        return Result::successWithInt(0);
    }

    /**
     * Compares the pairs in `temp.owe_pairs` for every link that sends and writes the result.
     * The comparison reads what each link confirmed, never the satellite, because a sync writes
     * the satellite before it records the read, and a change it found but has not recorded yet
     * must not be sent over.
     *
     * @param list<int>|null $connectionIds
     * @return Result<int>
     */
    private function compare(?array $connectionIds): Result
    {
        $category = LogCategory::forClass(self::class);
        $scope = $connectionIds === null ? '' : ' AND m.connection_id IN (SELECT value FROM json_each(:connections))';
        $bindings = $connectionIds === null ? [] : [':connections' => [Json::encodeValue(array_values($connectionIds)) ?? '[]', SQLITE3_TEXT]];
        /* sql-identifier: the scope is one of two literals, and HeldTagLink and ConnectionInUseSql build their tests from literal aliases */
        $links = $this->runner->fetchAll(
            "SELECT m.id, m.connection_id, c.type FROM tag_mappings m JOIN connections c ON c.id = m.connection_id
              WHERE m.enabled = 1 AND m.direction IN ('outbound', 'bidirectional')
                AND m.tag_id IN (SELECT DISTINCT tag_id FROM temp.owe_pairs)
                AND m.id NOT IN (SELECT mapping_id FROM temp.clearing_links)
                AND " . ConnectionInUseSql::predicate('m.connection_id') . '
                AND ' . HeldTagLink::isNotHeldSql('m') . $scope . '
              ORDER BY m.connection_id, m.id',
            $bindings,
            'links that send',
            $category,
        );
        if ($links->isFailure()) {
            return $links;
        }
        $byConnection = [];
        foreach ($links->getValue() as $row) {
            $byConnection[RowCast::int($row['connection_id'] ?? null)]['type'] = RowCast::string($row['type'] ?? null);
            $byConnection[RowCast::int($row['connection_id'] ?? null)]['links'][] = RowCast::int($row['id'] ?? null);
        }

        $written = 0;
        foreach ($byConnection as $connectionId => $connection) {
            $one = $this->compareConnection($connectionId, $connection['type'], $connection['links']);
            if ($one->isFailure()) {
                return $one;
            }
            $written += $one->getValue();
        }
        foreach (self::OWE_TEARDOWN as $sql) {
            /* sql-identifier: every statement is a literal of this class */
            $dropped = $this->runner->execute($sql, [], 'compare teardown', $category);
            if ($dropped->isFailure()) {
                return $dropped;
            }
        }

        return Result::successWithInt($written, sprintf('The comparison with each connection added or dropped %s that wait to be sent.', CountFormatter::withNoun($written, 'tag change', 'tag changes')), LogLevel::Debug);
    }

    /**
     * Compares the pairs of one connection's links with what each link confirmed. A title whose
     * items hold the tag on some and not all counts as holding it, as a read counts it, so a tag
     * one library of a server dropped is neither sent back nor read as a removal. A title whose
     * items no read answered since the update is compared with what the satellite stored, which
     * is what its last read before the update said. A hidden pair and a title the connection
     * does not have owe nothing.
     *
     * @param list<int> $mappingIds
     * @return Result<int>
     */
    private function compareConnection(int $connectionId, string $type, array $mappingIds): Result
    {
        $category = LogCategory::forClass(self::class);
        $mediaServer = MediaServerService::tryFrom($type) !== null;
        $artists = $mediaServer ? Result::successWithBool(false) : TitleTagLinkMatch::tagsArtists($this->runner, $connectionId);
        if ($artists->isFailure()) {
            return $artists;
        }
        $lidarr = $artists->getValue();
        $bindings = [
            ':connection_id' => [$connectionId, SQLITE3_INTEGER],
            ':mapping_ids' => [Json::encodeValue($mappingIds) ?? '[]', SQLITE3_TEXT],
        ];

        // A Lidarr artist holds a tag while any of its albums is on, so every album of an artist
        // named owes the same send, and the answer for the artist confirms them all.
        $pairs = $lidarr
            ? 'SELECT album.media_title_id, m.id AS mapping_id
                 FROM (SELECT p.media_title_id FROM temp.owe_pairs p
                       UNION
                       SELECT sibling.media_title_id FROM temp.owe_pairs p
                         JOIN mediamanager_titles own ON own.connection_id = :connection_id AND own.media_title_id = p.media_title_id
                         JOIN mediamanager_titles sibling ON sibling.connection_id = own.connection_id
                          AND sibling.artist_remote_id = own.artist_remote_id
                        WHERE own.artist_remote_id IS NOT NULL) album
                 CROSS JOIN tag_mappings m
                WHERE m.id IN (SELECT value FROM json_each(:mapping_ids))'
            : 'SELECT DISTINCT p.media_title_id, m.id AS mapping_id FROM temp.owe_pairs p
                 JOIN tag_mappings m ON m.tag_id = p.tag_id AND m.id IN (SELECT value FROM json_each(:mapping_ids))';
        $on = $lidarr
            ? self::ARTIST_ALBUM_ON
            : 'EXISTS (SELECT 1 FROM media_title_tags t WHERE t.media_title_id = i.media_title_id AND t.tag_id = m.tag_id)';
        // A tag only an Auto Tagging rule turned on is no reason to send while the app's own rule adds it.
        $ruleHold = $mediaServer
            ? '0'
            : "EXISTS (SELECT 1 FROM media_title_tags given WHERE given.media_title_id = i.media_title_id AND given.tag_id = m.tag_id
                                                          AND given.source_kind = 'rule') AND " . TitleTagMappingScopeSql::appRuleAddsTag();
        // A title whose items no read answered since the update is compared with what its last
        // read before the update stored, because a media server's sync reads an item again only
        // when it changed there, and the first read of it would record just that.
        $unread = $this->runner->fetchColumnList(
            "SELECT DISTINCT p.media_title_id FROM ({$pairs}) p
              WHERE NOT EXISTS (SELECT 1 FROM tag_connection_items k
                                 WHERE k.connection_id = :connection_id AND k.media_title_id = p.media_title_id AND k.tags_read_at IS NOT NULL)",
            $bindings + [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'titles unread since the update',
            $category,
        );
        if ($unread->isFailure()) {
            return $unread;
        }
        $stored = TitleTagLinkMatch::build($this->runner, $connectionId, $mediaServer, $mappingIds, array_map(RowCast::int(...), $unread->getValue()));
        if ($stored->isFailure()) {
            return $stored;
        }
        $confirmed = "CASE
                WHEN EXISTS (SELECT 1 FROM tag_connection_items k
                              WHERE k.connection_id = :connection_id AND k.media_title_id = i.media_title_id AND k.tags_read_at IS NOT NULL)
                    THEN COALESCE(r.confirmed, 0)
                WHEN NOT EXISTS (SELECT 1 FROM temp.link_item_held h WHERE h.mapping_id = m.id AND h.media_title_id = i.media_title_id) THEN 0
                WHEN EXISTS (SELECT 1 FROM temp.link_items li WHERE li.media_title_id = i.media_title_id
                                AND NOT EXISTS (SELECT 1 FROM temp.link_item_held h WHERE h.mapping_id = m.id
                                                   AND h.media_title_id = li.media_title_id AND h.remote_item_id = li.remote_item_id)) THEN 2
                ELSE 1
            END";
        /* sql-identifier: the pair source, the on test, the rule hold, and what was confirmed are literals chosen above, and TitleTagMappingScopeSql builds the reach from a literal column */
        $result = $this->runner->execute(
            "INSERT OR REPLACE INTO temp.owe_result (mapping_id, media_title_id, operation, held)
             SELECT mapping_id, media_title_id,
                    CASE
                        WHEN rule_held THEN NULL
                        WHEN tag_on AND held = 0 THEN 'add'
                        WHEN NOT tag_on AND held IN (1, 2) THEN 'remove'
                    END,
                    held
               FROM (SELECT m.id AS mapping_id, i.media_title_id, {$ruleHold} AS rule_held, {$on} AS tag_on, {$confirmed} AS held
                       FROM ({$pairs}) i
                       JOIN tag_mappings m ON m.id = i.mapping_id
                       LEFT JOIN tag_mapping_titles r ON r.mapping_id = m.id AND r.media_title_id = i.media_title_id
                      WHERE " . TitleTagMappingScopeSql::reachesTitle('i.media_title_id') . "
                        AND NOT EXISTS (SELECT 1 FROM tag_mapping_exclusions hidden
                                         WHERE hidden.mapping_id = m.id AND hidden.media_title_id = i.media_title_id)
                        AND EXISTS (SELECT 1 FROM tag_connection_items k
                                     WHERE k.connection_id = :connection_id AND k.media_title_id = i.media_title_id))",
            $bindings + [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'compare states with what each link confirmed',
            $category,
        );
        if ($result->isFailure()) {
            return $result;
        }
        $dropped = TitleTagLinkMatch::drop($this->runner);
        if ($dropped->isFailure()) {
            return $dropped;
        }

        $now = DbClock::now();
        $owed = $this->runner->execute(
            "INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, confirmed_at, send_operation, send_state, attempts, available_at)
             SELECT mapping_id, media_title_id, held, NULL, operation, 'waiting', 0, :now FROM temp.owe_result WHERE operation IS NOT NULL
             ON CONFLICT (mapping_id, media_title_id) DO UPDATE SET
                 send_operation = excluded.send_operation, send_state = 'waiting', attempts = 0, last_error = NULL,
                 available_at = excluded.available_at, sent_at = NULL
             WHERE tag_mapping_titles.send_operation IS NOT excluded.send_operation",
            [':now' => [$now, SQLITE3_TEXT]],
            'owe sends',
            $category,
        );
        if ($owed->isFailure()) {
            return $owed;
        }
        $cleared = $this->runner->execute(
            'UPDATE tag_mapping_titles
                SET send_operation = NULL, send_state = NULL, attempts = 0, last_error = NULL, available_at = NULL, sent_at = NULL
              WHERE send_state IS NOT NULL
                AND (mapping_id, media_title_id) IN (SELECT mapping_id, media_title_id FROM temp.owe_result WHERE operation IS NULL)',
            [],
            'let go of sends no longer owed',
            $category,
        );
        if ($cleared->isFailure()) {
            return $cleared;
        }
        $reset = $this->runner->execute('DELETE FROM temp.owe_result', [], 'reset compare result', $category);
        if ($reset->isFailure()) {
            return $reset;
        }

        return Result::successWithInt($owed->getValue() + $cleared->getValue());
    }

    /**
     * Runs one statement over a list of row ids, in chunks.
     *
     * @param list<int> $ids
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<int>
     */
    private function byIds(array $ids, string $sqlTemplate, array $bindings, string $context): Result
    {
        $ids = array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
        $changed = 0;
        foreach (array_chunk($ids, SettingsRegistry::TITLE_TAG_SELECTION_CHUNK_SIZE) as $chunk) {
            $placeholders = [];
            $chunkBindings = $bindings;
            foreach ($chunk as $index => $id) {
                $placeholder = ':id' . $index;
                $placeholders[] = $placeholder;
                $chunkBindings[$placeholder] = [$id, SQLITE3_INTEGER];
            }
            /* sql-identifier: the template is a literal of a caller of this class, over a run of named placeholders, one per bound id */
            $ran = $this->runner->execute(sprintf($sqlTemplate, implode(', ', $placeholders)), $chunkBindings, $context, LogCategory::forClass(self::class));
            if ($ran->isFailure()) {
                return $ran;
            }
            $changed += $ran->getValue();
        }

        return Result::successWithInt($changed);
    }
}
