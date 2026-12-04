<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Notices\NoticeKind;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;

/**
 * Writes the `refresh.` rows a {@see LeavesRefreshOwed} step declares, during the forward walk.
 *
 * It runs against the database at the step's own version, so it reads only the
 * `library_paths` and `libraries` columns every supported version has, and the liveness
 * column both tables used before v89. The write is `INSERT OR IGNORE`, because a crash
 * before the stamp runs the step and this again.
 */
final class OwedRefreshRecorder
{
    private const string CATEGORY = self::class;

    public function __construct(
        private readonly SqliteConnection    $db,
        private readonly SchemaDdlOperations $ddl,
    ) {}

    /**
     * Creates `notices` when it is missing, so a step below v129 can be recorded.
     *
     * @return Result<null>
     */
    public function ensureTable(): Result
    {
        /* sql-identifier: noticesDdl() returns a literal */
        if ($this->db->exec(CurrentSchema::noticesDdl()) === false) {
            return Result::databaseFailure('Could not create notices: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('The notices table is present.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Records each refresh `$step` declares for the libraries it affects now.
     *
     * A declaration that affects no library writes no row.
     *
     * @return Result<int> the number of rows written
     */
    public function record(LeavesRefreshOwed $step): Result
    {
        $pathsResult = $this->livePathTypes();
        if ($pathsResult->isFailure()) {
            return $pathsResult;
        }
        $pathTypes = $pathsResult->getValue();

        $written = 0;
        foreach ($step->owedRefreshes() as $refresh) {
            $libraryIds = [];
            foreach ($pathTypes as [$libraryId, $pathType]) {
                if ($refresh->affectsPathType($pathType)) {
                    $libraryIds[] = $libraryId;
                }
            }
            if ($libraryIds === []) {
                continue;
            }

            $insert = $this->insert($refresh->key, OwedRefresh::encodeLibraryIds($libraryIds));
            if ($insert->isFailure()) {
                return $insert;
            }
            $written += $insert->getValue();
        }

        return Result::successWithInt($written, sprintf('Recorded %d owed refreshes.', $written), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The library id and media type of every live path of a live library.
     *
     * @return Result<list<array{int, string}>>
     */
    private function livePathTypes(): Result
    {
        $exists = $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN ('libraries', 'library_paths')");
        if ($exists !== 2) {
            return Result::successWithArray([], 'No library tables yet.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $sql = $this->ddl->columnExists('library_paths', 'deleted_at')
            ? 'SELECT lp.library_id, lp.media_type FROM library_paths lp JOIN libraries l ON l.id = lp.library_id
               WHERE lp.deleted_at IS NULL AND l.deleted_at IS NULL'
            : 'SELECT lp.library_id, lp.media_type FROM library_paths lp JOIN libraries l ON l.id = lp.library_id
               WHERE lp.is_deleted = 0 AND l.is_deleted = 0';
        /* sql-identifier: one of two literal queries, chosen by the liveness column this version has */
        $rows = $this->db->query($sql);
        if ($rows === false) {
            return Result::databaseFailure('Could not read the library paths: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $fetched = $rows->fetchAll(SQLITE3_ASSOC);
        $rows->finalize();
        if ($fetched === false) {
            return Result::databaseFailure('Could not read the library paths: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $pathTypes = [];
        foreach ($fetched as $row) {
            $pathTypes[] = [RowCast::int($row['library_id'] ?? 0), RowCast::string($row['media_type'] ?? '')];
        }

        return Result::successWithArray($pathTypes, 'Library paths read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<int> */
    private function insert(string $key, string $payloadJson): Result
    {
        $statement = $this->db->prepare(
            'INSERT OR IGNORE INTO notices (notice_key, payload_json, raised_at) VALUES (:key, :payload_json, :raised_at)',
        );
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the owed refresh insert: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $statement->bindValue(':key', NoticeKind::Refresh->storedKey($key), SQLITE3_TEXT);
        $statement->bindValue(':payload_json', $payloadJson, SQLITE3_TEXT);
        $statement->bindValue(':raised_at', DbClock::now(), SQLITE3_TEXT);
        $result = $statement->execute();
        if ($result === false) {
            $error = $this->db->lastErrorMsg();
            $statement->close();
            return Result::databaseFailure('Could not record the owed refresh ' . $key . ': ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $written = $this->db->changes();
        $result->finalize();
        $statement->close();

        return Result::successWithInt($written, 'Owed refresh ' . $key . ' recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
