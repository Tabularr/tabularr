<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;

/**
 * Reads a person's photo URL, the media server connections linked to their credited titles, and
 * the photo a metadata provider credits them with.
 */
final class PersonPhotoRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, SqliteRunnerFactory $factory, LoggerInterface $logger)
    {
        $this->runner = $factory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /** Returns null for an unknown person, an absent URL or a failed read. */
    /**
     * The version of a person's photo, from the address it is fetched from: the photo URL a media
     * server gave, or a metadata provider connection's key and the provider's photo path. The cast
     * panel names it in the photo's address and the photo route keys its cache by it, so a photo
     * from another address shows at once.
     */
    public static function photoVersion(string $origin): string
    {
        return substr(sha1($origin), 0, 16);
    }

    public function fetchPhotoUrl(int $personId): ?string
    {
        $result = $this->runner->fetchOne(
            'SELECT photo_url FROM people WHERE id = :id',
            [':id' => [$personId, SQLITE3_INTEGER]],
            __METHOD__,
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure() || $result->getValue() === null) {
            return null;
        }

        $url = trim(RowCast::string($result->getValue()['photo_url'] ?? null));
        return $url !== '' ? $url : null;
    }

    /**
     * The newest photo path a metadata provider connection in use credits the person with, with the
     * key and type of the connection that wrote it, or else the newest one a connection that is off
     * wrote, whose photo Tabularr shows only from what it already holds, or null for none or a
     * failed read. The connection is never one that is deleted.
     *
     * @return array{config_key: string, type: string, photo_path: string}|null
     */
    public function fetchProviderPhoto(int $personId): ?array
    {
        /* sql-identifier: ConnectionInUseSql and the winning row builders give static SQL over literal aliases */
        $result = $this->runner->fetchOne(
            'SELECT c.config_key, c.type, mtp.provider_photo_path FROM media_title_people mtp
               JOIN connections c ON c.id = mtp.provider_connection_id AND c.deleted_at IS NULL
              WHERE mtp.person_id = :id AND mtp.provider_photo_path IS NOT NULL
              ORDER BY ' . ConnectionInUseSql::predicate('mtp.provider_connection_id') . ' DESC, mtp.updated_at DESC, mtp.id DESC',
            [':id' => [$personId, SQLITE3_INTEGER]],
            __METHOD__,
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure() || $result->getValue() === null) {
            return null;
        }
        $row = $result->getValue();

        return [
            'config_key' => RowCast::string($row['config_key'] ?? null),
            'type'       => RowCast::string($row['type'] ?? null),
            'photo_path' => RowCast::string($row['provider_photo_path'] ?? null),
        ];
    }

    /**
     * The config keys of the connections in use of these types that hold a title the person is
     * credited on, grouped by type in connection order, so a connection that is off or deleted
     * never fetches a person's photo.
     *
     * @param non-empty-list<string> $types Media server types, the `service` of their satellite rows.
     * @return array<string, list<string>>
     */
    public function fetchLinkedConnectionKeys(int $personId, array $types): array
    {
        $connectionTypes = SqlFragment::inList('c.type', $types, new SqlPlaceholderAllocator());
        // A satellite row counts only under its own connection's type, as each sync stamps it.
        /* sql-identifier: the IN list is a SqlFragment run of bound placeholders */
        $result = $this->runner->fetchAll(
            'SELECT /* bulk-read-allow: one row per connection */ c.type, c.config_key FROM connections c
             WHERE ' . $connectionTypes->sql . ' AND c.deleted_at IS NULL AND EXISTS (
                 SELECT 1 FROM media_title_people mtp
                 JOIN mediaserver_titles mst ON mst.media_title_id = mtp.media_title_id
                 WHERE mtp.person_id = :id AND mst.connection_id = c.id AND mst.service = c.type
                   AND ' . ConnectionInUseSql::predicate('mst.connection_id') . '
             ) ORDER BY c.id',
            [':id' => [$personId, SQLITE3_INTEGER]] + $connectionTypes->bindings,
            __METHOD__,
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return [];
        }

        $keys = [];
        foreach ($result->getValue() as $row) {
            $keys[RowCast::string($row['type'] ?? null)][] = RowCast::string($row['config_key'] ?? null);
        }
        return $keys;
    }
}
