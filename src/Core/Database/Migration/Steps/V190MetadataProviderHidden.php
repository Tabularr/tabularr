<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v189 to v190: a person's choices for a title record when they hid it from Metadata Matches for
 * a metadata provider. Only Unhide clears it, so a search made again keeps it hidden.
 */
final class V190MetadataProviderHidden implements MigrationStep
{
    public function targetVersion(): int
    {
        return 190;
    }

    public function describe(): string
    {
        return 'Recording titles a person hid from Metadata Matches';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('metadataprovider_title_choices', 'hidden_at', 'TEXT');

        return Result::success('Hidden column added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
