<?php

declare(strict_types=1);

namespace App\MediaManager\TitleFolders;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\TitleHistory\TitleChangeCause;
use App\Library\TitleHistory\TitleHistory;
use App\MetadataProvider\Support\ShownTitleIdentity;

/**
 * The `media_title_folder_choices` rows: the title folder names kept on purpose.
 *
 * A mark is user data, so only the user's own Keep and Stop Keeping change it, and a task that
 * gives a folder a name of Tabularr's own, as Shorten Long Paths for Windows does, and a confirmed
 * purge of its title deletes it.
 */
class MediaTitleFolderChoiceRepository
{
    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Marks the title's folder name as kept with the id the media manager holds, replacing an
     * earlier mark of the title. The user's own Keep passes no reason.
     *
     * @return Result<int>
     */
    public function keep(int $mediaTitleId, string $folderName, string $managerId, string $now, string $reason = ''): Result
    {
        return $this->runner->execute(
            'INSERT INTO media_title_folder_choices (media_title_id, folder_name, manager_id, kept_at, reason)
             VALUES (:media_title_id, :folder_name, :manager_id, :now, :reason)
             ON CONFLICT(media_title_id) DO UPDATE SET
                 folder_name = excluded.folder_name,
                 manager_id = excluded.manager_id,
                 kept_at = excluded.kept_at,
                 reason = excluded.reason',
            [
                ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':folder_name'    => [$folderName, SQLITE3_TEXT],
                ':manager_id'     => [$managerId, SQLITE3_TEXT],
                ':now'            => [$now, SQLITE3_TEXT],
                ':reason'         => [$reason, SQLITE3_TEXT],
            ],
            'keep',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Marks the name a task gives the folder of the title at `$titlePath` as kept on purpose, with
     * the {@see MediaTitleFolderChoice} reason that says what gave it, before the folder moves, so
     * no later run gives the media manager's name or the format's back. A mark of a folder that did
     * not move matches no folder and changes nothing. The answer is how many titles were marked,
     * which is 0 for a folder the library holds no title at.
     *
     * @return Result<int>
     */
    public function keepGivenName(string $titlePath, string $folderName, string $managerId, string $reason, string $now): Result
    {
        return $this->asTabularr(fn(): Result => $this->runner->execute(
            'INSERT INTO media_title_folder_choices (media_title_id, folder_name, manager_id, kept_at, reason)
             SELECT mt.id, :folder_name, :manager_id, :now, :reason FROM media_titles mt WHERE mt.title_path = :title_path
             ON CONFLICT(media_title_id) DO UPDATE SET
                 folder_name = excluded.folder_name,
                 manager_id = excluded.manager_id,
                 kept_at = excluded.kept_at,
                 reason = excluded.reason',
            [
                ':title_path'  => [PathNormalizer::normalize($titlePath), SQLITE3_TEXT],
                ':folder_name' => [$folderName, SQLITE3_TEXT],
                ':manager_id'  => [$managerId, SQLITE3_TEXT],
                ':now'         => [$now, SQLITE3_TEXT],
                ':reason'      => [$reason, SQLITE3_TEXT],
            ],
            'keepGivenName',
            LogCategory::forClass(self::class),
        ), 'keepGivenName');
    }

    /**
     * Takes back the mark {@see keepGivenName()} gave the title at `$titlePath` for `$folderName`,
     * when its folder did not move, so the title is left with no mark. A mark any other run or
     * person gave it since stays.
     *
     * @return Result<int>
     */
    public function forgetGivenName(string $titlePath, string $folderName, string $reason): Result
    {
        return $this->asTabularr(fn(): Result => $this->runner->execute(
            'DELETE FROM media_title_folder_choices
              WHERE media_title_id IN (SELECT mt.id FROM media_titles mt WHERE mt.title_path = :title_path)
                AND folder_name = :folder_name
                AND reason = :reason',
            [
                ':title_path'  => [PathNormalizer::normalize($titlePath), SQLITE3_TEXT],
                ':folder_name' => [$folderName, SQLITE3_TEXT],
                ':reason'      => [$reason, SQLITE3_TEXT],
            ],
            'forgetGivenName',
            LogCategory::forClass(self::class),
        ), 'forgetGivenName');
    }

    /**
     * Runs a write a task makes, and names it Tabularr's in the Title History, whose trigger otherwise says a person kept the folder name.
     *
     * @param callable(): Result<int> $write
     * @return Result<int>
     */
    private function asTabularr(callable $write, string $context): Result
    {
        return $this->transactions->runSavepoint(fn(): Result => TitleHistory::recordOn($this->runner, TitleChangeCause::tabularr(), $write), $context);
    }

    /**
     * Removes the title's mark, so the report shows its folder for every difference again.
     *
     * @return Result<int>
     */
    public function forget(int $mediaTitleId): Result
    {
        return $this->runner->execute(
            'DELETE FROM media_title_folder_choices WHERE media_title_id = :media_title_id',
            [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'forget',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The mark of the title at a folder, or null when its folder name is not kept.
     *
     * @return Result<?MediaTitleFolderChoice>
     */
    public function findForTitlePath(string $titlePath): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT k.media_title_id, k.folder_name, k.manager_id, k.kept_at, k.reason
               FROM media_titles mt
               JOIN media_title_folder_choices k ON k.media_title_id = mt.id
              WHERE mt.title_path = :title_path',
            [':title_path' => [PathNormalizer::normalize($titlePath), SQLITE3_TEXT]],
            'findForTitlePath',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableObject($found === null ? null : MediaTitleFolderChoice::fromRow($found), MediaTitleFolderChoice::class, 'Read the kept folder name.', LogLevel::Debug);
    }

    /**
     * The years the library holds for the title at a folder: the year the title shows, its own or
     * a provider's, and the year each media manager in use holds it with, which a folder format
     * writes into the folder's name. Shorten
     * Long Paths for Windows reads by them where the year stands in a folder's name.
     *
     * @return Result<list<int>>
     */
    public function yearsOfTitleAt(string $titlePath): Result
    {
        $rows = $this->runner->fetchAll(
            /* sql-identifier: the year is ShownTitleIdentity's code-built SQL, the connection test ConnectionInUseSql's, and the path is bound */
            'SELECT year FROM (SELECT ' . ShownTitleIdentity::titleYearSql('mt') . ' AS year FROM media_titles mt
              WHERE mt.title_path = :title_path) WHERE year IS NOT NULL
             UNION
             SELECT mm.year FROM media_titles mt
               JOIN mediamanager_titles mm ON mm.media_title_id = mt.id
              WHERE mt.title_path = :title_path AND mm.year IS NOT NULL AND ' . ConnectionInUseSql::predicate('mm.connection_id'),
            [':title_path' => [PathNormalizer::normalize($titlePath), SQLITE3_TEXT]],
            'yearsOfTitleAt',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(
            array_values(array_unique(array_map(static fn(array $row): int => RowCast::int($row['year'] ?? null), $rows->getValue()))),
            'Read the years of the title.',
            LogLevel::Debug,
        );
    }

    /**
     * The title each file belongs to, keyed by file id. A file with no title is left out.
     *
     * @param list<int> $mediaFileIds
     * @return Result<array<int, int>>
     */
    public function titleIdsForFiles(array $mediaFileIds): Result
    {
        $titles = [];
        foreach (array_chunk(array_values(array_unique($mediaFileIds)), 500) as $chunk) {
            $ids = SqlBoundValues::of($chunk, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            /* sql-identifier: a run of named placeholders, one per bound id */
            $rows = $this->runner->fetchAll(
                'SELECT mf.id AS media_file_id, mi.media_title_id
                   FROM media_files mf
                   JOIN media_items mi ON mi.id = mf.media_item_id
                  WHERE mf.id IN (' . $ids->sql . ')
                    AND mi.media_title_id IS NOT NULL',
                $ids->bindings,
                'titleIdsForFiles',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $titles[RowCast::int($row['media_file_id'] ?? null)] = RowCast::int($row['media_title_id'] ?? null);
            }
        }

        return Result::successWithArray($titles, 'Read the titles of the files.', LogLevel::Debug);
    }
}
