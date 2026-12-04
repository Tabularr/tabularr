<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRows;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\MetadataProvider\Details\MetadataProviderDetailRows;
use App\MetadataProvider\Repositories\MetadataProviderDetailRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;

/**
 * What changing a connection's Details to Keep does to the rows it holds.
 *
 * Turning Detailed on marks every title the connection holds due within the daily refresh's spread,
 * so the refresh asks each title again, details included, a slice a day over
 * {@see SettingsRegistry::METADATA_PROVIDER_REFETCH_SPREAD_DAYS} days rather than all at once. The
 * day each title was fetched stays as it is, so the Last Fetched column shows that real day, and the
 * delete of rows not fetched for {@see SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS} days counts
 * from it.
 * Turning it off leaves the rows to Delete Provider Details, which deletes them a range of titles
 * at a time, and the dialog that asks first counts them here. The rows are the links of the four
 * lists {@see MetadataProviderDetailPurge} deletes, and the Detailed rows
 * {@see MetadataProviderDetailRows} writes, such as the releases and the trailers.
 */
final readonly class MetadataProviderDetailsSwitch
{
    public function __construct(
        private MetadataProviderTitleRepository $titles,
        private ConnectionRows $rows,
        private MetadataProviderDetailRepository $detailedRows,
        private MetadataProviderDetailRows $detailed,
    ) {}

    /**
     * Marks every title of the connection due within the spread.
     *
     * @return Result<int> the titles the daily refresh asks again within the spread
     */
    public function turnedOn(int $connectionId, \DateTimeImmutable $today): Result
    {
        return $this->titles->markRefetchDue($connectionId, MetadataProviderRefetchSpread::latestDueInstant($today), MetadataProviderRefetchSpread::detailedDueDay($today));
    }

    /**
     * The rows the connection keeps in its Details group, which turning Detailed off deletes.
     *
     * @return Result<int>
     */
    public function keptRows(int $connectionId): Result
    {
        $row = $this->rows->runner()->fetchOne(
            /* sql-identifier: the purge's own statement, which names the LINK_TABLES keys and binds the connection */
            MetadataProviderDetailPurge::countStatement(),
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'provider details count',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $detailed = $this->detailedRows->countForConnection($connectionId);
        if ($detailed->isFailure()) {
            return $detailed;
        }

        return Result::successWithInt(RowCast::int($row->getValue()['row_count'] ?? null) + array_sum($detailed->getValue()), 'Provider details counted.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the rows the connection keeps in its Details group, a step at a time.
     *
     * @return \Generator<int, Result<int>> the rows each step deleted
     */
    public function delete(int $connectionId): \Generator
    {
        yield from MetadataProviderDetailPurge::clear($this->rows, $connectionId, SettingsRegistry::CONNECTION_CLEAR_ROW_CHUNK);
        do {
            $step = $this->detailed->forgetConnection($connectionId, SettingsRegistry::CONNECTION_CLEAR_ROW_CHUNK);
            yield $step;
        } while ($step->isSuccess() && $step->getValue() > 0);
    }
}
