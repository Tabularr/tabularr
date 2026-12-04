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
 * v179 to v180: a person's choices for a title record that it is not on a metadata provider,
 * with the time and the folder name the decision was made under. The matcher searches the
 * title again once its folder name changes.
 */
final class V180MetadataProviderNotOnProvider implements MigrationStep
{
    public function targetVersion(): int
    {
        return 180;
    }

    public function describe(): string
    {
        return 'Recording titles a person marked as not on a metadata provider';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('metadataprovider_title_choices', 'not_on_provider_at', 'TEXT');
        $ddl->addColumnIfMissing('metadataprovider_title_choices', 'not_on_provider_folder', 'TEXT');

        return Result::success('Not on provider columns added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
