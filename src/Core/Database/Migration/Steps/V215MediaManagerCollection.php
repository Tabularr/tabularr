<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Config\Model\MediaKind;
use App\Core\Database\Migration\LeavesRefreshOwed;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\OwedRefreshCost;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * v214 to v215: adds `mediamanager_titles.collection`, the collection Radarr puts a movie in, and gives
 * stored field orders the one Collection ships with.
 *
 * The column fills on the next read of every movie from Radarr, from the answer the app already asks Radarr for. The step
 * owes a merge of the library, which the next scan repays with no request, because the media servers
 * no longer give a title's collection. A stored order of Collection stays as it is.
 */
final class V215MediaManagerCollection implements MigrationStep, LeavesRefreshOwed
{
    private const string SETTING = 'metadata.field_precedence';

    /** The order Collection ships with at this version. */
    private const array ORDER = ['servarr', 'themoviedb', 'thetvdb', 'mediainfo', '-', 'plex', 'jellyfin', 'emby'];

    public function targetVersion(): int
    {
        return 215;
    }

    public function describe(): string
    {
        return 'Keeping the collection Radarr puts a movie in';
    }

    /** @return list<OwedRefresh> */
    public function owedRefreshes(): array
    {
        return [
            new OwedRefresh(
                key       : 'radarr_collections',
                preset    : 'force-populate-servarr',
                mediaKinds: [MediaKind::Movie],
                title     : 'Radarr collections',
                benefit   : 'Shows the collection Radarr puts each movie in, and gives it to the movie.',
                cost      : OwedRefreshCost::Heavy,
            ),
        ];
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('mediamanager_titles', 'collection', 'TEXT');
        if ($ddl->columnExists('app_settings', 'setting_value')) {
            $ordered = $this->orderStoredFields($db);
            if ($ordered->isFailure()) {
                return $ordered;
            }
        }
        $owed = $db->exec(
            "INSERT INTO metadata_merge_debts (job_id, recorded_at)
             SELECT 0, strftime('%Y-%m-%d %H:%M:%S', 'now')
              WHERE EXISTS (SELECT 1 FROM media_titles)
             ON CONFLICT (job_id) DO NOTHING",
        );
        if ($owed === false) {
            return Result::databaseFailure('Could not owe the merge of the collections: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Media manager collection added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Adds Collection's shipped order to a stored map without one. An install that stored no map reads
     * the shipped one.
     *
     * @return Result<null>
     */
    private function orderStoredFields(SqliteConnection $db): Result
    {
        $select = $db->prepare('SELECT id, setting_value FROM app_settings WHERE setting_key = :key');
        $update = $db->prepare('UPDATE app_settings SET setting_value = :value WHERE id = :id');
        if ($select === false || $update === false) {
            return Result::databaseFailure('Could not prepare the field orders: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $select->bindValue(':key', self::SETTING, SQLITE3_TEXT);
        $result = $select->execute();
        $rows = $result === false ? false : $result->fetchAll(SQLITE3_ASSOC);
        if ($result !== false) {
            $result->finalize();
        }
        $select->close();
        if ($rows === false) {
            $update->close();

            return Result::databaseFailure('Could not read the field orders: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($rows as $row) {
            $orders = Json::decodeValue(RowCast::string($row['setting_value'] ?? null), $problem);
            if (!is_array($orders) || isset($orders['collection'])) {
                continue;
            }
            $orders['collection'] = self::ORDER;
            $update->reset();
            $update->bindValue(':value', Json::encodeValue($orders), SQLITE3_TEXT);
            $update->bindValue(':id', RowCast::int($row['id'] ?? null), SQLITE3_INTEGER);
            if ($update->execute() === false) {
                $update->close();

                return Result::databaseFailure('Could not store the order of Collection: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }
        $update->close();

        /** @var Result<null> */
        return Result::success('Field orders read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
