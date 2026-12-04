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
use App\Core\Utils\RowCast;
use App\Library\Identity\ChangedRows;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerNfoEcho;
use App\MetadataProvider\MetadataProviderIdChanges;

/**
 * Keeps `echoes_nfo` of the media server rows in step with the NFO files Tabularr wrote, see
 * {@see MediaServerNfoEcho}.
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
                /* sql-identifier: the table is a literal of the map above, the predicate static SQL over it, the IN list a SqlFragment */
                $judged = $this->runner->executeReturning(
                    'UPDATE ' . $table . ' SET echoes_nfo = ' . $predicate . ' WHERE ' . $where . ' AND echoes_nfo <> ' . $predicate
                    . ' RETURNING service, echoes_nfo' . ($table === 'mediaserver_titles' ? ', media_title_id' : ''),
                    $in->bindings,
                    'judgeNfoEchoes',
                    LogCategory::forClass(self::class),
                );
                if ($judged->isFailure()) {
                    return $judged;
                }
                $changed += count($judged->getValue());
                foreach ($judged->getValue() as $row) {
                    $titleId = RowCast::int($row['media_title_id'] ?? null);
                    if ($titleId < 1) {
                        continue;
                    }
                    $changes?->title($titleId);
                    if (RowCast::int($row['echoes_nfo'] ?? null) === 1 && MediaServerService::tryFrom(RowCast::string($row['service'] ?? null))?->writesCast() === true) {
                        $newlyEchoed[] = $titleId;
                    }
                }
            }
        }
        $this->providerFetches->castLost(array_values(array_unique($newlyEchoed)));

        return Result::successWithInt($changed, 'Media server rows compared with the NFO files Tabularr wrote.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
