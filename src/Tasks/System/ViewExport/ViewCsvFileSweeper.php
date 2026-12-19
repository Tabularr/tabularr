<?php

declare(strict_types=1);

namespace App\Tasks\System\ViewExport;

use App\Config\AppDataRoot;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Files\FolderListing;
use App\Core\Files\ProducedFile;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;

/**
 * Removes the file an Export Table View as CSV run saved once its run is gone, so the data root's exports
 * folder holds the files of the runs the Task Monitor still lists and nothing more.
 *
 * Delete Runs and Prune History and Logs call it after they delete runs. It compares the folder
 * with the `jobs` table rather than taking the ids those callers deleted, so a file left behind
 * by a run deleted before this sweep existed goes too. Only a file named as {@see ViewCsvFile}
 * names one is touched, because a person may keep files of their own in the folder.
 */
final readonly class ViewCsvFileSweeper
{
    private const string FILE_NAME_PATTERN = '/^media-table-([1-9][0-9]{0,18})\.csv$/';

    private SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private LoggerInterface $logger,
        private ResultHandler $resultHandler,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $this->logger,
            SqliteRetryPolicy::defaultRead(),
        );
    }

    /**
     * Deletes the export file of every run the `jobs` table no longer has. A file that cannot
     * be deleted is a warning and stays for the next sweep.
     *
     * @return Result<int> the number of files deleted
     */
    public function removeFilesOfGoneRuns(): Result
    {
        $dir = AppDataRoot::exportsDir();
        $names = is_dir($dir) ? @FolderListing::scan($dir) : [];
        if ($names === false) {
            return Result::fileSystemFailure('The exports folder ' . LogText::path($dir) . ' could not be listed.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $jobIds = [];
        foreach ($names as $name) {
            if (preg_match(self::FILE_NAME_PATTERN, $name, $match) === 1) {
                $jobIds[] = (int) $match[1];
            }
        }
        if ($jobIds === []) {
            return Result::successWithInt(0, 'No run saved an export file.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $idsJson = Json::encodeValue($jobIds);
        if ($idsJson === null) {
            return Result::invalidJsonFailure('Could not encode the export run IDs as JSON: ' . json_last_error_msg())->withCategory(LogCategory::forClass(self::class));
        }
        $gone = $this->sqliteStatementRunner->fetchColumnList(
            'SELECT value FROM json_each(:ids) WHERE value NOT IN (SELECT id FROM jobs)',
            [':ids' => [$idsJson, SQLITE3_TEXT]],
            'ViewCsvFileSweeper gone runs',
            LogCategory::forClass(self::class),
        );
        if ($gone->isFailure()) {
            return $gone;
        }

        $deleted = 0;
        foreach ($gone->getValue() as $jobId) {
            if (ProducedFile::delete(ViewCsvFile::path($jobId))->log($this->resultHandler, __METHOD__)->isSuccess()) {
                $deleted++;
            }
        }

        return Result::successWithInt(
            $deleted,
            sprintf(NameMark::fromStars('Deleted %s that *Export Table View as CSV* saved for runs that are gone.'), CountFormatter::withNoun($deleted, 'file', 'files')),
            $deleted > 0 ? LogLevel::Info : LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
