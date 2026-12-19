<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Creates `runtime.cache_speech_profiles`, which keeps the speech profile of each video read for
 * a subtitle sync, and `runtime.media_file_owed_speech_profiles`, the videos whose profile is
 * asked for. Both start empty, because nothing has read a profile yet.
 */
final class R107SpeechProfiles implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 107;
    }

    public function describe(): string
    {
        return 'Keeping the speech of each video read for a subtitle sync';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach ([...RuntimeSchema::speechProfileStatements(), ...RuntimeSchema::owedSpeechProfileStatements()] as $sql) {
            /* sql-identifier: speechProfileStatements() and owedSpeechProfileStatements() return only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.cache_speech_profiles: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.cache_speech_profiles is ready.', LogLevel::Debug)->withCategory($category);
    }
}
