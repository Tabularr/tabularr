<?php

declare(strict_types=1);

namespace App\MediaManager\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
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

/**
 * The `mediamanager_title_absences` satellite records that a title was offered to a media
 * manager and the answer was no item of its own: no match, or an item another title holds.
 *
 * `mediamanager_titles.remote_updated_at` answers when a title was synced. It cannot answer
 * whether it was ever asked, because a title Sonarr, Radarr or Lidarr has never heard of
 * looks like a title whose scan was interrupted before its Servarr phase ran, since both
 * have no stamp. That ambiguity is why the plain-scan gap-fill is confined to titles a scan
 * changed, and therefore why an interrupted scan leaves columns blank. An absence row resolves
 * it.
 *
 * An absence row is written only when the service answered. Writing one because Sonarr was
 * unreachable marks the title already asked and retires its owed read, turning a
 * transient outage into permanent data loss, which is the failure this table exists to
 * prevent. {@see \App\Connections\Servarr\Services\ServarrSyncService} therefore writes only inside its
 * fetch-failure bracket, and withdraws on a non-zero failure delta as it withdraws freshness
 * stamps.
 *
 * These rows are regenerable Tier-1 data. They hold no identity, and the purge deletes them
 * with their title. A row left behind for a re-created title suppresses that title's
 * recovery, so the purge coverage is a requirement rather than hygiene.
 */
class MediaManagerTitleAbsenceRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(MainDatabase $mainDatabase, private readonly LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Record that these titles were probed and matched nothing.
     *
     * It upserts rather than inserting or ignoring, because a title another title held before
     * becomes a plain no match. A title that was already a plain no match keeps its row as it
     * is, so `probed_at` says since when the answer has held, and every forced media manager pass
     * over titles the manager still does not hold writes no row. Callers pass the whole batch.
     *
     * @param list<int> $mediaTitleIds
     * @return Result<null>
     */
    public function recordUnmatched(array $mediaTitleIds, string $probedAt): Result
    {
        $ids = array_values(array_unique(array_filter($mediaTitleIds, static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            /** @var Result<null> */
            return Result::success('No titles to record.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        foreach ($ids as $mediaTitleId) {
            $result = $this->sqliteStatementRunner->execute(
                'INSERT INTO mediamanager_title_absences (media_title_id, probed_at)
                 VALUES (:media_title_id, :probed_at)
                 ON CONFLICT(media_title_id) DO UPDATE SET probed_at = excluded.probed_at, held_by_media_title_id = NULL
                 WHERE mediamanager_title_absences.held_by_media_title_id IS NOT NULL',
                [
                    ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                    ':probed_at'      => [$probedAt, SQLITE3_TEXT],
                ],
                'recordUnmatched',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
        }

        $this->logger->debug('Recorded ' . CountFormatter::withNoun(count($ids), 'unmatched title probe', 'unmatched title probes') . '.', LogCategory::forClass(self::class));

        /** @var Result<null> */
        return Result::success('Unmatched probes recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Record that the media manager holds each title's item at another title, keyed by the
     * title answered and valued by the title that holds it.
     *
     * Lidarr keeps one album per release group, so a second folder of one album is answered
     * this way. The row answers the title's owed read like a no match, and the detail panel
     * names the holder's folder. A title held by the same title as before keeps its row as it is.
     *
     * @param array<int, int> $holderByTitleId
     * @return Result<null>
     */
    public function recordHeldElsewhere(array $holderByTitleId, string $probedAt): Result
    {
        $recorded = 0;
        foreach ($holderByTitleId as $mediaTitleId => $holderTitleId) {
            if ($mediaTitleId < 1 || $holderTitleId < 1 || $mediaTitleId === $holderTitleId) {
                continue;
            }
            $result = $this->sqliteStatementRunner->execute(
                'INSERT INTO mediamanager_title_absences (media_title_id, probed_at, held_by_media_title_id)
                 VALUES (:media_title_id, :probed_at, :held_by)
                 ON CONFLICT(media_title_id) DO UPDATE SET probed_at = excluded.probed_at,
                     held_by_media_title_id = excluded.held_by_media_title_id
                 WHERE mediamanager_title_absences.held_by_media_title_id IS NOT excluded.held_by_media_title_id',
                [
                    ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                    ':probed_at'      => [$probedAt, SQLITE3_TEXT],
                    ':held_by'        => [$holderTitleId, SQLITE3_INTEGER],
                ],
                'recordHeldElsewhere',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $recorded++;
        }

        $this->logger->debug('Recorded ' . CountFormatter::withNoun($recorded, 'title', 'titles') . ' held at another title.', LogCategory::forClass(self::class));

        /** @var Result<null> */
        return Result::success('Held-elsewhere probes recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Drop absence rows for these titles.
     *
     * It is called on two occasions. A title that matched this run carries a freshness stamp,
     * so a stale unmatched row beside it would contradict that. And a title whose probe
     * happened inside a bracket that then recorded a fetch failure has an answer that cannot
     * be trusted to have come from the service.
     *
     * @param list<int> $mediaTitleIds
     * @return Result<null>
     */
    public function forget(array $mediaTitleIds): Result
    {
        $ids = array_values(array_unique(array_filter($mediaTitleIds, static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            /** @var Result<null> */
            return Result::success('No titles to forget.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        foreach (array_chunk($ids, 900) as $chunk) {
            $in = SqlFragment::placeholders(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

            $result = $this->sqliteStatementRunner->execute(
                'DELETE FROM mediamanager_title_absences WHERE media_title_id IN (' . $in->sql . ')',
                $in->bindings,
                'forget',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
        }

        /** @var Result<null> */
        return Result::success('Probes cleared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Whether an absence row exists for this title, which answers its owed read. */
    public function hasAbsence(int $mediaTitleId): bool
    {
        if ($mediaTitleId < 1) {
            return false;
        }

        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT 1 AS present FROM mediamanager_title_absences WHERE media_title_id = :media_title_id',
            [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'hasAbsence',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            $this->logger->error('hasAbsence failed: ' . $fetchResult->getMessage(), LogCategory::forClass(self::class));
            return false;
        }

        return $fetchResult->getValue() !== null;
    }
}
