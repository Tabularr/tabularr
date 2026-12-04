<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Renames the recorded task options `update_servarr` and `remove_from_servarr` inside
 * `runtime.job_settings` to their media manager names.
 *
 * A staged output's Accept reads its staging run's recorded default from here. The whole
 * quoted token is replaced, because an unescaped quoted token in valid JSON is a complete key.
 * See docs/MEDIA_MANAGERS.md "The satellite tables".
 */
final class R15MediaManagerOptionKeys implements RuntimeMigrationStep
{
    /** @var array<string, string> */
    private const array OPTION_KEYS = [
        'update_servarr'      => 'update_media_manager',
        'remove_from_servarr' => 'remove_from_media_manager',
    ];

    public function targetVersion(): int
    {
        return 15;
    }

    public function describe(): string
    {
        return 'Renaming the recorded media manager task options';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $statement = $main->prepare(
            'UPDATE "runtime"."job_settings" SET settings_json = replace(settings_json, :old, :new)'
            . ' WHERE instr(settings_json, :needle) > 0',
        );
        if ($statement === false) {
            $message = 'Could not prepare the job_settings option rename: ' . $main->lastErrorMsg();
            $logger->error($message, LogCategory::forClass(self::class));

            return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
        }

        foreach (self::OPTION_KEYS as $old => $new) {
            $statement->reset();
            $statement->bindValue(':old', '"' . $old . '"', SQLITE3_TEXT);
            $statement->bindValue(':new', '"' . $new . '"', SQLITE3_TEXT);
            $statement->bindValue(':needle', '"' . $old . '"', SQLITE3_TEXT);
            if ($statement->execute() === false) {
                $message = $main->lastErrorMsg();
                $statement->close();

                return Result::databaseFailure('Could not rename ' . $old . ' in runtime.job_settings: ' . $message)
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }
        $statement->close();

        return Result::success('Renamed the media manager option keys in runtime.job_settings.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
