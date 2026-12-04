<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Config\Model\MediaKind;
use App\Core\Database\Migration\LeavesRefreshOwed;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\OwedRefreshCost;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * v272 to v273: keeps the season and episode numbers each source shows, Sonarr's figures of a
 * season, and moves the Not Sent to Plex columns into the Plex groups.
 *
 * A media server's season gains its season number, and Sonarr's seasons and episodes gain Sonarr's
 * own numbers, or Lidarr's disc and track numbers, with three of Sonarr's figures of each season.
 * The columns arrive empty, and the next Scan & Update fills them, as it fills the episode order
 * Jellyfin and Emby now keep for a show, from answers it already asks for. A Jellyfin or Emby
 * library of series loses its incremental baseline, so that read is a full one.
 *
 * The columns Title, Season / Disc, and Episode / Track had for the fields Tabularr does not send
 * to Plex are now Plex Title, Plex Season / Disc, and Plex Episode / Track's Not Sent by Tabularr,
 * so a saved preset that showed one shows the new one in its place, with its width and its name.
 */
final class V273SourceNumbers implements MigrationStep, LeavesRefreshOwed
{
    /** The old key of each Not Sent column and its key in the Plex group. */
    public const array MOVED_KEYS = [
        'title.plex_not_sent'  => 'plex_title.not_sent',
        'volume.plex_not_sent' => 'plex_volume.not_sent',
        'entry.plex_not_sent'  => 'plex_entry.not_sent',
    ];

    public function targetVersion(): int
    {
        return 273;
    }

    public function describe(): string
    {
        return 'Keeping the season and episode numbers that Sonarr and each media server show';
    }

    /** @return list<OwedRefresh> */
    public function owedRefreshes(): array
    {
        return [
            new OwedRefresh(
                key       : 'source_season_numbers',
                preset    : 'scan-and-update',
                mediaKinds: [MediaKind::Series, MediaKind::Music],
                title     : 'Season and episode numbers from Sonarr and the media servers',
                benefit   : 'Shows the season and episode numbers that Sonarr, Plex, Jellyfin, and Emby show for each file, how many episodes of each season Sonarr has a file for, how many it lists, and their size on disk, and the episode order that Jellyfin and Emby set for a show.',
                cost      : OwedRefreshCost::Heavy,
            ),
        ];
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (CurrentSchema::SOURCE_NUMBER_COLUMNS as $table => $columns) {
            foreach ($columns as $column => $definition) {
                $ddl->addColumnIfMissing($table, $column, $definition);
                if (!$ddl->columnExists($table, $column)) {
                    return self::failure(sprintf('Could not add %s.%s: %s', $table, $column, $db->lastErrorMsg()));
                }
            }
        }
        if ($ddl->columnExists('mediaserver_libraries', 'remote_saved_watermark') && $db->exec(
            "UPDATE mediaserver_libraries SET remote_saved_watermark = NULL, walked_entry_total = NULL
              WHERE service IN ('jellyfin', 'emby') AND COALESCE(library_type, '') NOT IN ('movies', 'music')
                AND remote_saved_watermark IS NOT NULL",
        ) === false) {
            return self::failure('Could not clear the incremental baselines: ' . $db->lastErrorMsg());
        }
        if ($ddl->columnExists('ui_presets', 'config_json')) {
            $moved = self::moveSavedKeys($db);
            if ($moved->isFailure()) {
                return $moved;
            }
        }

        return Result::success('Source season and episode numbers ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes the new key of each moved column into every saved preset that names an old one. A
     * preset whose JSON cannot be read is left as it is, because the app reads it the same way.
     *
     * @return Result<null>
     */
    private static function moveSavedKeys(SqliteConnection $db): Result
    {
        $select = $db->prepare("SELECT id, config_json FROM ui_presets WHERE config_json LIKE '%plex_not_sent%'");
        $update = $db->prepare('UPDATE ui_presets SET config_json = :config, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
        if ($select === false || $update === false) {
            return self::failure('Could not prepare the move of the saved Not Sent columns: ' . $db->lastErrorMsg());
        }
        $result = $select->execute();
        $rows = $result === false ? false : $result->fetchAll(SQLITE3_ASSOC);
        if ($result !== false) {
            $result->finalize();
        }
        $select->close();
        if ($rows === false) {
            $update->close();

            return self::failure('Could not read the saved presets: ' . $db->lastErrorMsg());
        }
        foreach ($rows as $row) {
            $config = Json::decodeValue(RowCast::string($row['config_json'] ?? null), $problem);
            if (!is_array($config)) {
                continue;
            }
            $update->reset();
            $update->bindValue(':config', Json::encodeValue(self::moveKeys($config)), SQLITE3_TEXT);
            $update->bindValue(':id', RowCast::int($row['id'] ?? null), SQLITE3_INTEGER);
            if ($update->execute() === false) {
                $update->close();

                return self::failure('Could not move the saved Not Sent columns: ' . $db->lastErrorMsg());
            }
        }
        $update->close();

        /** @var Result<null> */
        return Result::success('Saved Not Sent columns moved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The config with every string that is an old key replaced by its new key, at any depth, so a
     * column list, a sort, and a pinned column all follow.
     *
     * @param array<array-key, mixed> $config
     * @return array<array-key, mixed>
     */
    public static function moveKeys(array $config): array
    {
        foreach ($config as $key => $value) {
            if (is_array($value)) {
                $config[$key] = self::moveKeys($value);
            } elseif (is_string($value) && isset(self::MOVED_KEYS[$value])) {
                $config[$key] = self::MOVED_KEYS[$value];
            }
        }

        return $config;
    }

    /** @return Result<null> */
    private static function failure(string $message): Result
    {
        /** @var Result<null> */
        return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
    }
}
