<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionDataCounter;
use App\Connections\Registry\ConnectionDataKind;
use App\Connections\Registry\ConnectionDataPurge;
use App\Connections\Registry\ConnectionRows;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\ImageCache\ArtworkCacheStore;
use App\Library\Identity\PeopleRepository;
use App\Library\Merge\MediaTitleOwedMergeRepository;

/**
 * Deletes everything a metadata provider connection stored: its titles, seasons, and episodes,
 * the names and credits it wrote, the people only those credits named, the records of its
 * passes, match attempts, and owed fetches, and its provider's login tokens and the matcher calibration's record of its
 * provider's answers. Each title it answered for is owed a merge. Every
 * provider's cached image goes too, because an image does not say which connection gave it.
 *
 * `metadataprovider_title_choices` stays, because a confirmed match is a person's decision and
 * a connection added again finds it.
 */
final readonly class MetadataProviderDataPurge implements ConnectionDataPurge
{
    /** What a person would miss, and the query that counts it. */
    private const array COUNTS = [
        [ConnectionDataKind::Titles, 'SELECT COUNT(*) AS row_count FROM metadataprovider_titles WHERE connection_id = :connection_id AND fetched_at IS NOT NULL'],
        [ConnectionDataKind::Episodes, 'SELECT COUNT(*) AS row_count FROM metadataprovider_entries WHERE connection_id = :connection_id'],
        [ConnectionDataKind::Credits, 'SELECT COUNT(*) AS row_count FROM media_title_people WHERE provider_connection_id = :connection_id'],
    ];

    /** The records of the connection's passes, matches, and fetches. */
    private const array SMALL_TABLES = [
        'DELETE FROM "runtime"."metadataprovider_passes" WHERE connection_id = :connection_id',
        'DELETE FROM "runtime"."metadataprovider_match_candidates" WHERE connection_id = :connection_id',
        'DELETE FROM "runtime"."metadataprovider_match_attempts" WHERE connection_id = :connection_id',
        'DELETE FROM "runtime"."metadataprovider_conversion_absences" WHERE connection_id = :connection_id',
        // The titles the connection owes an answer, in the owed work ledger, whose source is the connection.
        "DELETE FROM \"main\".\"scan_owed_work_items\" WHERE reason = 'provider-fetch' AND source = CAST(:connection_id AS TEXT)",
        // A login token names its provider and no connection, so every token of the provider goes.
        'DELETE FROM "runtime"."metadataprovider_tokens" WHERE service = (SELECT type FROM "main"."connections" WHERE id = :connection_id)',
        // The matcher calibration's record of the provider's answers names no connection either, so it goes the same way.
        'DELETE FROM "runtime"."metadataprovider_calibration_answers" WHERE provider = (SELECT type FROM "main"."connections" WHERE id = :connection_id)',
    ];

    public function __construct(
        private ConnectionRows $rows,
        private MediaTitleOwedMergeRepository $owedMerges,
        private PeopleRepository $people,
        private ArtworkCacheStore $artworkCache,
    ) {}

    public function clear(int $connectionId): \Generator
    {
        do {
            $credits = $this->people->deleteConnectionProviderCredits($connectionId, SettingsRegistry::METADATA_PROVIDER_CREDIT_CHUNK);
            if ($credits->isFailure()) {
                yield Result::databaseFailure($credits->getMessage())->withCategory(LogCategory::forClass(self::class));

                return;
            }
            $deleted = $credits->getValue()['credits'];
            if ($deleted > 0) {
                yield Result::successWithInt($deleted, 'Credits cleared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
        } while ($deleted > 0);
        foreach (['metadataprovider_titles', 'metadataprovider_volumes', 'metadataprovider_entries', 'metadataprovider_episode_orders'] as $table) {
            yield from $this->rows->delete($table, $connectionId, SettingsRegistry::CONNECTION_CLEAR_ROW_CHUNK, fn(array $ids): Result => $this->owe($table, $ids));
        }
        yield from $this->rows->delete('media_title_names', $connectionId, SettingsRegistry::CONNECTION_CLEAR_ROW_CHUNK);
        // The Details links keep no rowid to walk, so they go a range of titles at a time, and the
        // lookup rows no other connection's link names go after them.
        yield from MetadataProviderDetailPurge::clear($this->rows, $connectionId, SettingsRegistry::CONNECTION_CLEAR_ROW_CHUNK);
        $this->artworkCache->deleteKeysUnder(MetadataProviderImageKeys::ALL_PREFIXES);
        yield $this->rows->execute($connectionId, self::SMALL_TABLES);
    }

    public function countData(int $connectionId): Result
    {
        return ConnectionDataCounter::count($this->rows->runner(), $connectionId, self::COUNTS, LogCategory::forClass(self::class));
    }

    /**
     * Owes a merge of each title the rows belong to.
     *
     * @param list<int> $ids
     * @return Result<null>
     */
    private function owe(string $table, array $ids): Result
    {
        $in = SqlFragment::inList('id', $ids, new SqlPlaceholderAllocator());
        /* sql-identifier: $table is one of the four literals in clear() */
        $titles = $this->rows->runner()->fetchColumnList('SELECT DISTINCT media_title_id FROM ' . $table . ' WHERE ' . $in->sql, $in->bindings, 'titles losing a provider', LogCategory::forClass(self::class));

        return $titles->isFailure() ? $titles : $this->owedMerges->owe(array_map(RowCast::int(...), $titles->getValue()));
    }
}
