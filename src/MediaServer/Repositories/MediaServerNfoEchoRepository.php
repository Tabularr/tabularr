<?php

declare(strict_types=1);

namespace App\MediaServer\Repositories;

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
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Identity\ChangedRows;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerNfoEcho;
use App\MetadataProvider\MetadataProviderIdChanges;

/**
 * Keeps the marks of the media server rows that repeat an NFO file Tabularr wrote in step with the
 * files, in the tables of {@see MediaServerNfoEcho::TABLES}.
 *
 * A merge judges its titles first, because a sync may have read a file back since. While Tabularr wrote
 * no file it costs one read. A title newly judged so whose server writes cast owes a metadata provider
 * fetch with credits, because the cast is the file's.
 */
class MediaServerNfoEchoRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface $logger,
        private readonly MetadataProviderIdChanges $providerFetches,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Judges every row of the titles again, and writes the ones whose answer changed.
     *
     * @param list<int> $titleIds
     * @param ChangedRows|null $changes Takes the title of each item that changed its answer.
     * @return Result<int>
     */
    public function judgeTitles(array $titleIds, ?ChangedRows $changes = null): Result
    {
        $any = $this->runner->exists('SELECT 1 FROM nfo_files WHERE written_hash IS NOT NULL', [], 'nfoWasWritten', LogCategory::forClass(self::class));
        if ($any->isFailure() || !$any->getValue()) {
            return $any->isFailure() ? $any : Result::successWithInt(0, '', LogLevel::Debug);
        }
        $changed = 0;
        $newlyEchoed = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            foreach ([
                'mediaserver_titles'  => [MediaServerNfoEcho::titlePredicate('mediaserver_titles'), $in->sql],
                'mediaserver_volumes' => [MediaServerNfoEcho::volumePredicate('mediaserver_volumes'), 'media_volume_id IN (SELECT id FROM media_volumes WHERE ' . $in->sql . ')'],
                'mediaserver_entries' => [MediaServerNfoEcho::entryPredicate('mediaserver_entries'), 'media_entry_id IN (SELECT id FROM media_entries WHERE ' . $in->sql . ')'],
            ] as $table => [$predicate, $where]) {
                /* sql-identifier: the table is a literal of the map above, the predicates static SQL over it, the IN list a SqlFragment */
                $judged = $this->runner->fetchAll(
                    'SELECT /* bulk-read-allow: the rows of one chunk of 500 titles whose mark changes, three small values each */ id, service, title_id, judged FROM (SELECT id, service, ' . ($table === 'mediaserver_titles' ? 'media_title_id' : '0') . ' AS title_id, '
                    . $predicate . ' AS judged, ' . MediaServerNfoEcho::markedSql($table, $table) . ' AS held FROM ' . $table . ' WHERE ' . $where . ') WHERE judged <> held',
                    $in->bindings,
                    'judgeNfoEchoes',
                    LogCategory::forClass(self::class),
                );
                if ($judged->isFailure()) {
                    return $judged;
                }
                $marked = [];
                $cleared = [];
                foreach ($judged->getValue() as $row) {
                    $echoes = RowCast::int($row['judged'] ?? null) === 1;
                    if ($echoes) {
                        $marked[] = RowCast::int($row['id'] ?? null);
                    } else {
                        $cleared[] = RowCast::int($row['id'] ?? null);
                    }
                    $titleId = RowCast::int($row['title_id'] ?? null);
                    if ($titleId < 1) {
                        continue;
                    }
                    $changes?->title($titleId);
                    if ($echoes && MediaServerService::tryFrom(RowCast::string($row['service'] ?? null))?->writesCast() === true) {
                        $newlyEchoed[] = $titleId;
                    }
                }
                $written = $this->mark(MediaServerNfoEcho::TABLES[$table], $marked, $cleared);
                if ($written->isFailure()) {
                    return $written;
                }
                $changed += count($marked) + count($cleared);
            }
        }
        $this->providerFetches->castLost(array_values(array_unique($newlyEchoed)));

        return Result::successWithInt($changed, 'Media server rows compared with the NFO files Tabularr wrote.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Marks the rows `$marked` in `$echoes`, a table of {@see MediaServerNfoEcho::TABLES}, as rows that
     * repeat a file, and takes the mark of the rows `$cleared`.
     *
     * @param list<int> $marked
     * @param list<int> $cleared
     * @return Result<int>
     */
    private function mark(string $echoes, array $marked, array $cleared): Result
    {
        $written = 0;
        foreach ([
            'INSERT OR IGNORE INTO ' . $echoes . ' (' . MediaServerNfoEcho::ROW . ') SELECT value FROM json_each(:ids)' => $marked,
            'DELETE FROM ' . $echoes . ' WHERE ' . MediaServerNfoEcho::ROW . ' IN (SELECT value FROM json_each(:ids))' => $cleared,
        ] as $sql => $ids) {
            if ($ids === []) {
                continue;
            }
            /* sql-identifier: the table and its column are literals of MediaServerNfoEcho, and the ids are bound */
            $done = $this->runner->execute($sql, [':ids' => [Json::encodeValue($ids) ?? '[]', SQLITE3_TEXT]], 'markNfoEchoes', LogCategory::forClass(self::class));
            if ($done->isFailure()) {
                return $done;
            }
            $written += $done->getValue();
        }

        return Result::successWithInt($written);
    }
}
