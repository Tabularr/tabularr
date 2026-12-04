<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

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
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;

/**
 * Reads and writes `plexmatch_files`, the `.plexmatch` files the app wrote, one for each folder.
 * See docs/MEDIA_SERVERS.md "The .plexmatch files".
 */
class PlexmatchRepository
{
    private const string COLUMNS = 'folder_path, media_title_id, state_kind, content_hash, lines_json, episode_order, read_owed, written_at';

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /** @return Result<PlexmatchRecord|null> */
    public function find(string $folder): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM plexmatch_files WHERE folder_path = :folder_path',
            [':folder_path' => [self::key($folder), SQLITE3_TEXT]],
            'plexmatch file',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        /** @var Result<PlexmatchRecord|null> */
        return is_array($row->getValue())
            ? Result::successWithObject(PlexmatchRecord::fromRow($row->getValue()), '', LogLevel::Debug)
            : Result::success('Tabularr wrote no .plexmatch here.', LogLevel::Debug);
    }

    /**
     * The files the app wrote with these bytes.
     *
     * @return Result<list<PlexmatchRecord>>
     */
    public function withHash(string $hash): Result
    {
        return $this->read('instr(content_hash, :hash) > 0', [':hash' => [$hash, SQLITE3_TEXT]]);
    }

    /**
     * The files the app wrote for a title, wherever they are.
     *
     * @return Result<list<PlexmatchRecord>>
     */
    public function ofTitle(int $titleId): Result
    {
        return $this->read('media_title_id = :media_title_id', [':media_title_id' => [$titleId, SQLITE3_INTEGER]]);
    }

    /**
     * The files the app wrote for the titles that are at these folders now.
     *
     * @param list<string> $titlePaths
     * @return Result<list<PlexmatchRecord>>
     */
    public function ofTitlesAt(array $titlePaths): Result
    {
        $found = [];
        foreach (array_chunk($titlePaths, 500) as $chunk) {
            $in = SqlFragment::inList('title_path', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->read('media_title_id IN (SELECT id FROM media_titles WHERE ' . $in->sql . ')', $in->bindings);
            if ($rows->isFailure()) {
                return $rows;
            }
            $found = [...$found, ...$rows->getValue()];
        }

        return Result::successWithArray($found, '', LogLevel::Debug);
    }

    /** @return Result<list<PlexmatchRecord>> */
    public function all(): Result
    {
        return $this->read('1', []);
    }

    /** @return Result<int> */
    public function save(PlexmatchRecord $record): Result
    {
        return $this->runner->execute(
            'INSERT INTO plexmatch_files (' . self::COLUMNS . ')
             VALUES (:folder_path, :media_title_id, :state_kind, :content_hash, :lines_json, :episode_order, :read_owed, :written_at)
             ON CONFLICT (folder_path) DO UPDATE SET media_title_id = excluded.media_title_id, state_kind = excluded.state_kind,
                    content_hash = excluded.content_hash, lines_json = excluded.lines_json, episode_order = excluded.episode_order,
                    read_owed = excluded.read_owed, written_at = excluded.written_at',
            [
                ':folder_path'    => [self::key($record->folder), SQLITE3_TEXT],
                ':media_title_id' => [$record->titleId, $record->titleId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':state_kind'     => [$record->state->value, SQLITE3_TEXT],
                ':content_hash'   => [$record->hash, SQLITE3_TEXT],
                ':lines_json'     => [PlexmatchLine::toJson($record->lines), SQLITE3_TEXT],
                ':episode_order'  => [$record->order, SQLITE3_TEXT],
                ':read_owed'      => [$record->readOwed ? 1 : 0, SQLITE3_INTEGER],
                ':written_at'     => [$record->writtenAt !== '' ? $record->writtenAt : DbClock::now(), SQLITE3_TEXT],
            ],
            'plexmatch file write',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Takes a record back that a write did not follow.
     *
     * @return Result<int>
     */
    public function putBack(string $folder, ?PlexmatchRecord $before): Result
    {
        return $before === null ? $this->forget($folder) : $this->save($before);
    }

    /**
     * Follows a file that is in another folder now.
     *
     * @return Result<int>
     */
    public function move(string $from, string $to): Result
    {
        return $this->runner->execute(
            'UPDATE plexmatch_files SET folder_path = :to WHERE folder_path = :from',
            [':to' => [self::key($to), SQLITE3_TEXT], ':from' => [self::key($from), SQLITE3_TEXT]],
            'plexmatch file move',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<int> */
    public function forget(string $folder): Result
    {
        return $this->runner->execute(
            'DELETE FROM plexmatch_files WHERE folder_path = :folder_path',
            [':folder_path' => [self::key($folder), SQLITE3_TEXT]],
            'plexmatch file delete',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * @param array<string, array{0: int|float|string|null, 1: int}> $bindings
     * @return Result<list<PlexmatchRecord>>
     */
    private function read(string $where, array $bindings): Result
    {
        /* sql-identifier: $where is a literal of this class, with bound placeholders */
        $rows = $this->runner->fetchAll(
            /* bulk-read-allow: one row per series the app wrote a file for */
            'SELECT ' . self::COLUMNS . ' FROM plexmatch_files WHERE ' . $where . ' ORDER BY folder_path',
            $bindings,
            'plexmatch files',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(PlexmatchRecord::fromRow(...), $rows->getValue()), '', LogLevel::Debug);
    }

    private static function key(string $folder): string
    {
        return rtrim(PathNormalizer::normalize($folder), '/');
    }
}
