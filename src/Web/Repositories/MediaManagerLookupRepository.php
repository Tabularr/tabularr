<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Database\MainConnection;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\MediaManager\MediaManagerWinningRow;
use App\MediaManager\Models\MediaManagerCustomFormat;
use App\MediaManager\Models\MediaManagerTag;

/**
 * Provides lightweight in-memory lookup maps for the media manager reference tables, the tags
 * and the Servarr custom formats.
 * Intended for post-processing media table rows when the corresponding columns
 * are visible, and for resolving filter and style rule values. It loads the whole small
 * reference table once per call rather than joining.
 *
 * A remote Servarr id is namespaced per instance type, meaning Radarr against Sonarr, so
 * the maps are keyed by service first. The same numeric id can name two different tags or
 * formats across types, and flattening the service dimension away overwrites half the
 * names, so every map here keeps it. The tables are keyed by connection, and two
 * connections of one service fold into that service's map.
 *
 * No per-instance memo caching: FrankenPHP workers persist between requests, so
 * a cached map would go stale after a Servarr sync until the worker restarts.
 * The two reference tables are tiny (hundreds of rows), so a fresh read per call
 * is cheap; callers that need a map more than once per request load it once and
 * pass it down.
 */
class MediaManagerLookupRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainConnection $mainDatabase, private readonly LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Returns one tag name per remote tag id, per service. It resolves the JSON integer
     * arrays stored in mediamanager_titles.tags_json against the right instance type, because one
     * id can name a different tag in Radarr than in Sonarr.
     *
     * @return Result<array<string, array<int, string>>>
     */
    public function loadTagMapsByType(): Result
    {
        $fetchResult = $this->runner->fetchAll(
            'SELECT * FROM mediamanager_tags',
            [],
            'loadTagMapsByType',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $maps = [];
        foreach ($fetchResult->getValue() as $row) {
            $tag = MediaManagerTag::fromRow($row);
            $type = strtolower($tag->service);
            $maps[$type][(int) $tag->remoteTagId] = $tag->name;
        }

        return Result::successWithArray($maps, 'Tag maps by type loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Returns one custom-format name per custom format id, per service. It names the remote
     * ids the media table projects for `mediamanager_file.custom_formats` against the right
     * instance type.
     *
     * @return Result<array<string, array<int, string>>>
     */
    public function loadCustomFormatMapsByType(): Result
    {
        $fetchResult = $this->runner->fetchAll(
            'SELECT cf.*, c.type AS service
               FROM mediamanager_custom_formats cf
               JOIN connections c ON c.id = cf.connection_id',
            [],
            'loadCustomFormatMapsByType',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $maps = [];
        foreach ($fetchResult->getValue() as $row) {
            $cf = MediaManagerCustomFormat::fromRow($row);
            $type = strtolower(RowCast::string($row['service'] ?? null));
            $maps[$type][$cf->customFormatId] = $cf->name;
        }

        return Result::successWithArray($maps, 'Custom format maps by type loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Returns the lowercase instance `type`, such as radarr or sonarr, for every active
     * connection, keyed by `connection_id`. It resolves a media title's `connection_id` to
     * the instance type whose id namespace its tags and custom formats belong to.
     *
     * @return Result<array<int, string>>
     */
    public function loadConnectionTypeMap(): Result
    {
        $fetchResult = $this->runner->fetchAll(
            'SELECT id, type FROM connections WHERE deleted_at IS NULL',
            [],
            'loadConnectionTypeMap',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $map = [];
        foreach ($fetchResult->getValue() as $row) {
            $id = RowCast::int($row['id'] ?? null);
            $type = strtolower(RowCast::string($row['type'] ?? null));
            if ($id > 0 && $type !== '') {
                $map[$id] = $type;
            }
        }

        return Result::successWithArray($map, 'Connection type map loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Resolves a set of media-title ids to the lowercase instance `type`
     * (radarr / sonarr / …) of the connection each title belongs to. Titles with
     * no connection (or a deleted one) are simply absent from the result, so the
     * caller falls back to showing the raw id. One small query per table page.
     *
     * @param int[] $titleIds
     * @return Result<array<int, string>>
     */
    public function loadTitleConnectionTypeMap(array $titleIds): Result
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $titleIds), static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return Result::successWithArray([], 'No title IDs to resolve.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $in = SqlFragment::placeholders($ids, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        // The title's Servarr connection lives on the mediamanager_titles satellite now
        //; resolve via the winning row (lowest connection_id).
        /* sql-identifier: the winning subquery uses a static title correlation, and the id list carries bound placeholders */
        $fetchResult = $this->runner->fetchAll(
            "SELECT mt.id AS title_id, c.type AS type
               FROM media_titles mt
               JOIN mediamanager_titles st ON st.id = " . MediaManagerWinningRow::titleWinningIdSubquery('mt.id') . "
               JOIN connections c ON c.id = st.connection_id AND c.deleted_at IS NULL
              WHERE mt.id IN ({$in->sql})",
            $in->bindings,
            'loadTitleConnectionTypeMap',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $map = [];
        foreach ($fetchResult->getValue() as $row) {
            $titleId = RowCast::int($row['title_id'] ?? null);
            $type = strtolower(RowCast::string($row['type'] ?? null));
            if ($titleId > 0 && $type !== '') {
                $map[$titleId] = $type;
            }
        }

        return Result::successWithArray($map, 'Title connection type map loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
