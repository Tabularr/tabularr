<?php

declare(strict_types=1);

namespace App\MediaServer\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SharedStrings;
use App\Core\Database\SqliteBinder;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\UpsertChangeGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerAnotherWork;

/**
 * Writes `mediaserver_volumes`, one row per canonical volume per media-server connection,
 * which is a season on a show, with the number the server shows the season as.
 *
 * @phpstan-type MediaServerVolumeData = array{
 *     remote_id: string, remote_library_id?: string|null, guid?: string|null, volume_number?: int|null, title?: string|null, summary?: string|null,
 *     remote_added_at?: string|null, remote_updated_at?: string|null
 * }
 */
class MediaServerVolumeRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase                     $mainDatabase,
        SqliteRunnerFactory              $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Upserts a mediaserver_volumes row keyed (connection_id, remote_id).
     *
     * The overview is interned in `shared_strings` in the same transaction as the row. An
     * existing row is written only when a value differs, and a written row and an unchanged
     * one are both recorded in {@see MediaServerSeenRows}, as
     * {@see MediaServerFileRepository::upsertFile()} says.
     *
     * @param MediaServerVolumeData $data
     * @return Result<int>
     */
    public function upsertVolume(int $connectionId, MediaServerService $service, ?int $mediaVolumeId, array $data, string $now, bool $updates = true): Result
    {
        return $this->transactions->runSavepoint(
            fn(): Result => $this->writeVolume($connectionId, $service, $mediaVolumeId, $data, $now, $updates),
            'upsertVolume',
        );
    }

    /**
     * @param MediaServerVolumeData $data
     * @return Result<int>
     */
    private function writeVolume(int $connectionId, MediaServerService $service, ?int $mediaVolumeId, array $data, string $now, bool $updates): Result
    {
        $summaryId = SharedStrings::intern($this->sqliteStatementRunner, SharedStrings::KIND_OVERVIEW, $data['summary'] ?? null);
        if ($summaryId->isFailure()) {
            return $summaryId;
        }

        // A season of an item the judge set aside is not written, because the judge deletes it
        // after the walk, see MediaServerAnotherWork::setsAside().
        /* sql-identifier: UpsertChangeGuard assigns literal column names, and the set-aside condition is static SQL over bound placeholders */
        $stmt = $this->db->prepare(
            'INSERT INTO mediaserver_volumes
                (media_volume_id, connection_id, service, remote_library_id, remote_id, guid, volume_number, title, summary_id, remote_added_at, remote_updated_at, created_at, updated_at)
             SELECT
                 :media_volume_id, :connection_id, :service, :remote_library_id, :remote_id, :guid, :volume_number, :title, :summary_id, :remote_added_at, :remote_updated_at, :created_at, :updated_at
              WHERE NOT ' . MediaServerAnotherWork::setsAside('(SELECT c.media_title_id FROM media_volumes c WHERE c.id = :media_volume_id)', ':connection_id', ':remote_library_id') . '
             ON CONFLICT(connection_id, remote_id) DO UPDATE ' . UpsertChangeGuard::set('mediaserver_volumes', UpsertChangeGuard::incoming([
                'media_volume_id', 'remote_library_id', 'guid', 'volume_number', 'title', 'summary_id', 'remote_added_at', 'remote_updated_at',
            ]), onlyWhen: ':updates = 1'),
        );
        if ($stmt === false) {
            $this->logger->error('upsertVolume prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return Result::databaseFailure('upsertVolume prepare failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        SqliteBinder::bindIntOrNull($stmt, ':media_volume_id', $mediaVolumeId !== null && $mediaVolumeId > 0 ? $mediaVolumeId : null);
        $stmt->bindValue(':connection_id', $connectionId, SQLITE3_INTEGER);
        $stmt->bindValue(':service', $service->value, SQLITE3_TEXT);
        SqliteBinder::bindTextOrNull($stmt, ':remote_library_id', $data['remote_library_id'] ?? null);
        $stmt->bindValue(':remote_id', $data['remote_id'], SQLITE3_TEXT);
        SqliteBinder::bindTextOrNull($stmt, ':guid', $data['guid'] ?? null);
        SqliteBinder::bindIntOrNull($stmt, ':volume_number', $data['volume_number'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':title', $data['title'] ?? null);
        SqliteBinder::bindIntOrNull($stmt, ':summary_id', $summaryId->getValue());
        SqliteBinder::bindTextOrNull($stmt, ':remote_added_at', $data['remote_added_at'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':remote_updated_at', $data['remote_updated_at'] ?? null);
        $stmt->bindValue(':created_at', $now, SQLITE3_TEXT);
        $stmt->bindValue(':updates', $updates ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':updated_at', $now, SQLITE3_TEXT);
        $result = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'upsertVolume', LogCategory::forClass(self::class));
        if ($result->isFailure()) {
            $this->logger->error('Failed upsertVolume: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return $result;
        }
        // A written row is recorded too, because a pass on the same connection that writes it
        // again stamps it with its own marker, and this pass would then take it for stale.
        $seen = MediaServerSeenRows::record($this->sqliteStatementRunner, 'mediaserver_volumes', $connectionId, $data['remote_id'], $now);

        return $seen->isFailure() ? $seen : $result;
    }
}
