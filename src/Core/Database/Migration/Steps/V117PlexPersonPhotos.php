<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/** Stores Plex person keys and the photo URLs supplied by Plex. */
final class V117PlexPersonPhotos implements MigrationStep
{
    public function targetVersion(): int
    {
        return 117;
    }

    public function describe(): string
    {
        return 'Adding Plex person keys and photos';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (['plex_person_key', 'photo_url'] as $column) {
            if (!$ddl->columnExists('people', $column)) {
                $quotedColumn = SqlIdentifier::quote($column);
                if (!$db->exec("ALTER TABLE people ADD COLUMN {$quotedColumn} TEXT")) {
                    return Result::databaseFailure('Could not add Plex person metadata: ' . $db->lastErrorMsg())
                        ->withCategory(LogCategory::forClass(self::class));
                }
            }
        }
        if (!$db->exec('CREATE INDEX IF NOT EXISTS idx_people_plex_person_key ON people(plex_person_key)')) {
            return Result::databaseFailure('Could not index Plex person keys: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Plex person metadata is available.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
