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
 * v176 to v177: a metadata provider row keeps its poster, backdrop and artwork flags, and a
 * credit names the provider connection that wrote it, the provider's person id and the photo.
 *
 * A row fetched before this version holds no artwork, so its fetch time moves back to one day
 * past `METADATA_PROVIDER_REFETCH_AGE_DAYS`. The daily refresh then fetches it again, and the
 * expiry deletes it sooner, never later, than its real age allows.
 */
final class V177MetadataProviderArtwork implements MigrationStep
{
    public function targetVersion(): int
    {
        return 177;
    }

    public function describe(): string
    {
        return 'Keeping the artwork and credits a metadata provider answers';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (CurrentSchema::METADATA_PROVIDER_ARTWORK_COLUMNS as $table => $columns) {
            foreach ($columns as $column => $definition) {
                $ddl->addColumnIfMissing($table, $column, $definition);
            }
        }
        if ($db->exec(CurrentSchema::PROVIDER_CREDITS_INDEX) === false) {
            return Result::databaseFailure('Failed creating idx_media_title_people_provider: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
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

        return Result::success('Metadata provider artwork columns ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
