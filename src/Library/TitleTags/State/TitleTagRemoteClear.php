<?php

declare(strict_types=1);

namespace App\Library\TitleTags\State;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\HeldTagLink;
use App\Library\TitleTags\Remote\TitleTagMappingScopeSql;
use App\Library\TitleTags\Remote\TitleTagRemoteMatchesFactory;
use App\MediaServer\MediaServerService;

/**
 * Takes a link's tag off every title the connection holds it on, which Unlink and Clear and a
 * tag's delete with its clear do before the link goes. The titles here keep their tags
 * (decision 4 A of the redesign).
 *
 * The removals are sends like any other and wait until a read or an answer confirms them, so the
 * clear sends them at once and says how many did not reach the connection. While it sends, the
 * comparison leaves the link alone, so an answer that confirms a removal does not owe the tag
 * back.
 */
final class TitleTagRemoteClear
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaWriteTransaction $mediaWriteTransaction,
        private readonly TitleTagSends $sends,
        private readonly TitleTagSender $sender,
        private readonly TitleTagSendStatus $status,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Sends the removals of every link named and answers how many did not reach a connection.
     *
     * @param list<int> $mappingIds
     * @return Result<int> removals still owed
     */
    public function clear(array $mappingIds): Result
    {
        if ($mappingIds === []) {
            return Result::successWithInt(0, 'No connection tag to clear.', LogLevel::Debug);
        }
        foreach ($mappingIds as $mappingId) {
            $held = $this->sends->holdForClearing($mappingId);
            if ($held->isFailure()) {
                return $held;
            }
        }
        try {
            foreach ($mappingIds as $mappingId) {
                $owed = $this->oweRemovals($mappingId);
                if ($owed->isFailure()) {
                    return $owed;
                }
            }
            $drained = $this->sender->drainAll();
            if ($drained->isFailure()) {
                return $drained;
            }
            $pending = 0;
            foreach ($mappingIds as $mappingId) {
                $left = $this->status->pendingForMapping($mappingId);
                if ($left->isFailure()) {
                    return $left;
                }
                $pending += $left->getValue();
            }

            return Result::successWithInt($pending, 'Connection titles cleared.', LogLevel::Debug);
        } finally {
            foreach ($mappingIds as $mappingId) {
                $this->sends->releaseClearing($mappingId)->log($this->resultHandler, __METHOD__);
            }
        }
    }

    /**
     * Owes the removal on each title whose items the connection said hold the link's tag, as the
     * link confirmed it or its satellite row reads. A held link is refused, because the tag its id
     * names there now is another one.
     *
     * @return Result<int>
     */
    private function oweRemovals(int $mappingId): Result
    {
        /* sql-identifier: HeldTagLink builds the held test from the literal alias it is given */
        $mapping = $this->runner->fetchOne(
            'SELECT m.connection_id, m.remote_key, m.remote_name, c.type, c.name AS connection_name, t.label AS tag_label, '
                . HeldTagLink::columnsSql('m') . '
               FROM tag_mappings m
               JOIN connections c ON c.id = m.connection_id
               JOIN tags t ON t.id = m.tag_id
              WHERE m.id = :mapping_id',
            [':mapping_id' => [$mappingId, SQLITE3_INTEGER]],
            'link to clear',
            LogCategory::forClass(self::class),
        );
        if ($mapping->isFailure()) {
            return $mapping;
        }
        $row = $mapping->getValue();
        if ($row === null) {
            return Result::successWithInt(0, 'No connection tag to clear.', LogLevel::Debug);
        }
        $appName = RowCast::string($row['app_name'] ?? null);
        if (HeldTagLink::isHeldRow($row)) {
            return Result::invalidArgumentFailure(HeldTagLink::message(
                RowCast::string($row['tag_label'] ?? null),
                RowCast::string($row['connection_name'] ?? null),
                RowCast::string($row['remote_key'] ?? null),
                $appName,
                RowCast::string($row['remote_name'] ?? null),
                RowCast::bool($row['app_empty'] ?? null),
            ) . ($appName === '' ? '' : ' Clearing it would remove ' . LogText::name($appName) . ' instead.'))->withCategory(LogCategory::forClass(self::class));
        }
        $mediaServer = MediaServerService::tryFrom(RowCast::string($row['type'] ?? null)) !== null;
        $values = TitleTagRemoteMatchesFactory::create($this->runner)->values(RowCast::int($row['connection_id'] ?? null), $mediaServer, RowCast::string($row['remote_key'] ?? null));
        if ($values->isFailure()) {
            return $values;
        }
        $holds = TitleTagMappingScopeSql::remoteHoldsTag('mt.id', $mediaServer, $values->getValue(), new SqlPlaceholderAllocator());
        /* sql-identifier: TitleTagMappingScopeSql builds both predicates from the literal column names it is given */
        $titles = $this->runner->fetchColumnList(
            'SELECT mt.id FROM tag_mappings m
               JOIN media_titles mt ON ' . TitleTagMappingScopeSql::reachesTitle('mt.id') . '
              WHERE m.id = :mapping_id
                AND (' . $holds->sql . ' OR EXISTS (SELECT 1 FROM tag_mapping_titles r
                                                     WHERE r.mapping_id = m.id AND r.media_title_id = mt.id AND r.confirmed IN (1, 2)))',
            [':mapping_id' => [$mappingId, SQLITE3_INTEGER]] + $holds->bindings,
            'titles to clear',
            LogCategory::forClass(self::class),
        );
        if ($titles->isFailure()) {
            return $titles;
        }
        $ids = array_map(RowCast::int(...), $titles->getValue());

        return $this->mediaWriteTransaction->run(fn(): Result => $this->sends->oweRemovals($mappingId, $ids))
            ?? Result::databaseFailure('The removals of the clear could not be owed.');
    }
}
