<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Config\SettingsRegistry;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;

/**
 * v181 to v182: a metadata provider row keeps a title's banner, a season's poster and an
 * episode's still, and TheTVDB answers its artwork and people.
 *
 * A row fetched before this version holds none of them, so its fetch time moves back to one day
 * past `METADATA_PROVIDER_REFETCH_AGE_DAYS`, as V177 did. The daily refresh then fetches it again,
 * and the expiry deletes it sooner, never later, than its real age allows.
 */
final class V182MetadataProviderImages implements MigrationStep
{
    public function targetVersion(): int
    {
        return 182;
    }

    public function describe(): string
    {
        return 'Keeping the banners, season posters, and episode stills a metadata provider answers';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (CurrentSchema::METADATA_PROVIDER_IMAGE_COLUMNS as $table => $columns) {
            foreach ($columns as $column => $definition) {
                $ddl->addColumnIfMissing($table, $column, $definition);
            }
        }

        $refetchAt = DbClock::fromTimestamp((int) DbClock::parse(DbClock::now()) - (SettingsRegistry::METADATA_PROVIDER_REFETCH_AGE_DAYS + 1) * 86400);
        $stmt = $db->prepare('UPDATE metadataprovider_titles SET fetched_at = :refetch_at WHERE fetched_at > :refetch_at');
        if ($stmt === false) {
            return Result::databaseFailure('Failed preparing the metadata provider refetch: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':refetch_at', $refetchAt, SQLITE3_TEXT);
        if ($stmt->execute() === false) {
            return Result::databaseFailure('Failed marking the metadata provider rows for a refetch: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Metadata provider image columns ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
