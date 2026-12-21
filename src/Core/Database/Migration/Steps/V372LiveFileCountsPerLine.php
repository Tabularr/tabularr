<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v371 to v372: keeps the number of live video and audio files of each line in
 * `media_item_live_files`, which triggers on `media_files` keep, so a library scan that finds a new
 * file of a place whose every line holds a live file gives it a line of its own without reading those
 * files, see {@see CurrentSchema::liveFileCountStatements()}.
 *
 * It creates the table and its triggers and counts the live files of every line the database holds.
 * One transaction covers it, so a failure changes nothing, and a second run counts every line again.
 */
final class V372LiveFileCountsPerLine implements MigrationStep
{
    /**
     * The video and audio extensions of {@see \App\Core\Files\FileTypeService} when this step shipped,
     * so a later change to that map changes the triggers by a step of its own.
     */
    public const array EXTENSIONS = [
        'mkv', 'mp4', 'm4v', 'mov', 'avi', 'webm', 'wmv', 'wmx', 'asf', 'flv', 'f4v', 'ts', 'mts', 'm2ts', 'vob', 'mpg',
        'mpeg', 'm2v', 'divx', 'xvid', 'rm', 'rmvb', '3gp', '3g2', 'ogv', 'dv',
        'mp3', 'flac', 'aac', 'ogg', 'opus', 'wav', 'aiff', 'aif', 'alac', 'm4a', 'wma', 'mka', 'oga', 'ra', 'dts', 'ac3',
        'eac3', 'truehd', 'wv', 'ape', 'mp2', 'mpc', 'spx', 'tak', 'ofr', 'm4b', 'aifc', 'dsf',
    ];

    public function targetVersion(): int
    {
        return 372;
    }

    public function describe(): string
    {
        return 'Counting the live files of each line of versions';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin counting the live files of each line: ' . $db->lastErrorMsg())->withCategory($category);
        }
        foreach ([...CurrentSchema::liveFileCountStatements(self::EXTENSIONS), ...CurrentSchema::liveFileCountFillStatements(self::EXTENSIONS)] as $sql) {
            /* sql-identifier: liveFileCountStatements() and liveFileCountFillStatements() build their SQL from constants */
            if ($db->exec($sql) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not count the live files of each line: ' . $error)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the count of the live files of each line: ' . $error)->withCategory($category);
        }

        return Result::success('The live files of each line are counted.', LogLevel::Debug)->withCategory($category);
    }
}
