<?php

declare(strict_types=1);

namespace App\Library\Libraries;

use App\Config\Model\LibraryKind;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;

/**
 * Loads every active library_paths row once per process and caches them in memory. A work
 * folder's path is left out, because the media server sync that reads it never refreshes one.
 *
 * Rows are sorted longest path first, so the first match in a prefix scan is the most specific
 * configured path.
 *
 * Each entry carries an id, a path, a media_type, a title_depth and its
 * media_server_connection_ids, the row ids of the media servers that serve it. An empty list
 * is None.
 */
class LibraryPathCache
{
    public function __construct(
        private readonly MainDatabase     $mainDatabase,
        private readonly VersionedCache      $cache,
        private readonly SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface     $logger,
    ) {}

    /**
     * Returns all active library path rows, sorted longest path first.
     *
     * @return array<int, array{id: int, path: string, media_type: string, title_depth: int, media_server_connection_ids: list<int>}>
     */
    public function getAll(): array
    {
        return $this->cache->get(CacheNamespace::LIBRARY_PATHS, 'rows', function (): array {
            $db = $this->mainDatabase->getDb();
            $runner = $this->sqliteRunnerFactory->createStatementRunner($db, $this->logger);

            $fetchResult = $runner->fetchAll(
                'SELECT lp.id, lp.path, lp.media_type, lp.title_depth,
                        (SELECT group_concat(lpms.connection_id)
                           FROM library_path_media_servers lpms
                          WHERE lpms.library_path_id = lp.id) AS media_server_connection_ids
                 FROM library_paths lp
                 INNER JOIN libraries l ON l.id = lp.library_id AND l.deleted_at IS NULL AND l.kind = :kind
                 WHERE lp.deleted_at IS NULL
                 ORDER BY length(lp.path) DESC',
                [':kind' => [LibraryKind::Library->value, SQLITE3_TEXT]],
                'getAll',
                LogCategory::forClass(self::class),
            );

            $rows = [];
            if ($fetchResult->isFailure()) {
                return $rows;
            }

            foreach ($fetchResult->getValue() as $row) {
                $path = PathNormalizer::normalize(RowCast::string($row['path'] ?? ''));
                if ($path === '') {
                    continue;
                }
                $mediaType = RowCast::string($row['media_type'] ?? '');
                $rows[] = [
                    'id'                          => RowCast::int($row['id'] ?? null),
                    'path'                        => $path,
                    'media_type'                  => $mediaType !== '' ? $mediaType : 'unknown',
                    'title_depth'                 => max(1, RowCast::int($row['title_depth'] ?? null)),
                    'media_server_connection_ids' => self::parseConnectionIds($row['media_server_connection_ids'] ?? null),
                ];
            }

            return $rows;
        });
    }

    /**
     * `group_concat` gives a comma-separated string, or null when the path has no
     * binding rows at all.
     *
     * @return list<int>
     */
    private static function parseConnectionIds(mixed $raw): array
    {
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $ids = [];
        foreach (explode(',', $raw) as $part) {
            $id = (int) trim($part);
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
