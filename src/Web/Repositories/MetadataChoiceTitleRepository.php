<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Config\Model\MetadataSource;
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
use App\MetadataProvider\EpisodeOrders\EpisodeOrderRepository;
use App\MetadataProvider\Support\MetadataProviderWinningRow;

/** The titles of the Metadata Choices dialog, and what each metadata source holds of them. */
class MetadataChoiceTitleRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, SqliteRunnerFactory $sqliteRunnerFactory, LoggerInterface $logger)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The given titles that exist, in the order given.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, MetadataChoiceTitle>> Keyed by title id.
     */
    public function titles(array $titleIds): Result
    {
        $found = [];
        foreach (array_chunk($titleIds, 500) as $chunk) {
            $in = SqlFragment::inList('mt.id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                'SELECT mt.id, mt.kind, mt.title, mt.release_year, mt.title_path, mt.artist, d.certification
                   FROM media_titles mt LEFT JOIN media_title_details d ON d.media_title_id = mt.id WHERE ' . $in->sql,
                $in->bindings,
                'titles of metadata choices',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $title = MetadataChoiceTitle::fromRow($row);
                $found[$title->id] = $title;
            }
        }
        $titles = [];
        foreach ($titleIds as $id) {
            if (isset($found[$id])) {
                $titles[$id] = $found[$id];
            }
        }

        return Result::successWithArray($titles, 'Titles read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Each given title's fetched provider rows of connections that are on, the lowest connection of a
     * type first, so the first row of a type is the one {@see MetadataProviderWinningRow} picks.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, list<MetadataChoiceProviderRow>>> Keyed by title id.
     */
    public function providerRows(array $titleIds): Result
    {
        $rows = [];
        foreach (array_chunk($titleIds, 500) as $chunk) {
            $in = SqlFragment::inList('p.media_title_id', $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: connectionIsOn() is literal SQL over a literal column */
            $read = $this->runner->fetchAll(
                'SELECT p.media_title_id, p.connection_id, p.service, p.provider_id, p.match_kind, p.title, p.fetched_at, p.failed_at,
                        p.asked_language, p.asked_country, p.episodes_asked_language, p.episodes_fetched_at,
                        (SELECT COUNT(*) FROM metadataprovider_volumes v WHERE v.media_title_id = p.media_title_id AND v.connection_id = p.connection_id) AS seasons,
                        (SELECT COUNT(*) FROM metadataprovider_entries e WHERE e.media_title_id = p.media_title_id AND e.connection_id = p.connection_id) AS episodes,
                        CASE WHEN ' . EpisodeOrderRepository::NOT_FITTING . ' THEN json_array_length(p.episode_orders_json) ELSE 0 END AS orders
                   FROM metadataprovider_titles p
                  WHERE p.fetched_at IS NOT NULL AND ' . $in->sql . ' AND ' . MetadataProviderWinningRow::connectionIsOn('p.connection_id') . '
                  ORDER BY p.media_title_id, p.connection_id',
                $in->bindings,
                'provider rows of metadata choices',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue() as $row) {
                $rows[RowCast::int($row['media_title_id'] ?? null)][] = MetadataChoiceProviderRow::fromRow($row);
            }
        }

        return Result::successWithArray($rows, 'Provider rows read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many of the given titles no source gives an original title.
     *
     * @param list<int> $titleIds
     * @return Result<int>
     */
    public function countWithoutOriginalTitle(array $titleIds): Result
    {
        $with = 0;
        foreach (array_chunk($titleIds, 500) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            $count = $this->runner->fetchOne(
                "SELECT COUNT(*) AS c FROM media_title_details WHERE original_title <> '' AND " . $in->sql,
                $in->bindings,
                'titles with an original title',
                LogCategory::forClass(self::class),
            );
            if ($count->isFailure()) {
                return Result::databaseFailure($count->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            $with += RowCast::int($count->getValue()['c'] ?? 0);
        }

        return Result::successWithInt(count($titleIds) - $with, 'Counted.', LogLevel::Debug);
    }

    /**
     * How many of the given titles a source holds a row of. The files' own tags hold each album's.
     *
     * @param list<int> $titleIds
     * @return Result<int>
     */
    public function countHeldBy(MetadataSource $source, array $titleIds): Result
    {
        [$table, $service] = match (true) {
            $source->value === MetadataSource::SERVARR   => ['mediamanager_titles', ''],
            $source->value === MetadataSource::MEDIAINFO => ['', ''],
            $source->value === MetadataSource::NFO       => ['nfo_titles', ''],
            $source->isMetadataProvider()                => ['metadataprovider_titles', $source->value],
            default                                      => ['mediaserver_titles', $source->value],
        };
        if ($table === '') {
            return Result::successWithInt(count($titleIds), 'Counted.', LogLevel::Debug);
        }
        $held = 0;
        foreach (array_chunk($titleIds, 500) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: the table is one of the four named above */
            $count = $this->runner->fetchOne(
                'SELECT COUNT(DISTINCT media_title_id) AS c FROM ' . $table . ' WHERE ' . ($service === '' ? '' : 'service = :service AND ') . ($table === 'nfo_titles' ? 'is_winner = 1 AND ' : '') . $in->sql,
                $service === '' ? $in->bindings : [':service' => [$service, SQLITE3_TEXT]] + $in->bindings,
                'titles a source holds',
                LogCategory::forClass(self::class),
            );
            if ($count->isFailure()) {
                return Result::databaseFailure($count->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            $held += RowCast::int($count->getValue()['c'] ?? 0);
        }

        return Result::successWithInt($held, 'Counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
