<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\GeneralSearchIndexSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Library\Files\MediaWriteTransaction;

/**
 * Sets the trigram index of the file names aside while a library scan adds many files, and
 * builds it once when the walk ends.
 *
 * Three triggers on `media_files` keep `fts5_search_file_names` in step, and the insert trigger
 * costs each new file about 1 ms and 14 pages of the write-ahead log, so a first scan of a
 * library of more than 500,000 files spent 8 to 18 minutes on it where building the whole index once
 * takes about 20 s. A walk about to pass {@see SettingsRegistry::SCAN_FILE_NAME_INDEX_ASIDE_FILES}
 * new files drops the three triggers in one transaction and writes the rest without them, and
 * when the walk ends, however it ends, the index is built again from `media_files` and the
 * triggers are made again in one transaction, so no write lands between the two. A walk that
 * adds fewer files keeps the triggers, because a rebuild reads every file of the library.
 *
 * The missing insert trigger is the record that the index is set aside, so nothing else has to be
 * written: a scan whose process died, or that was stopped, leaves the triggers missing, and the
 * next library scan, or the background runner's next start while no scan runs, finds the index out
 * of step and builds it. Meanwhile the Media table's search still finds every file, because
 * {@see \App\Web\Query\MediaTableSearchCandidates} reads the files the index does not hold yet, the
 * ones whose id is above the largest it holds, by their names.
 *
 * Each step is one transaction and asks the schema what it finds, so a second scan, or a runner
 * start, that builds the index while a scan still has it set aside leaves the index whole and the
 * triggers in place, and the scan's own end then finds nothing to do.
 */
class FileNameIndexPause
{
    private const string INSERT_TRIGGER = GeneralSearchIndexSchema::FILE_NAMES . '_ai';

    /** The three triggers that keep the index, which a pause drops together. */
    private const array TRIGGERS = [
        GeneralSearchIndexSchema::FILE_NAMES . '_ai',
        GeneralSearchIndexSchema::FILE_NAMES . '_ad',
        GeneralSearchIndexSchema::FILE_NAMES . '_au',
    ];

    /** Whether this walk set the index aside, so its end builds the index again. */
    private bool $setAsideByThisWalk = false;

    private readonly SqliteStatementRunner $statements;

    public function __construct(
        private readonly MainDatabase          $mainDatabase,
        private readonly MediaWriteTransaction $mediaWriteTransaction,
        private readonly LoggerInterface       $logger,
        private readonly MonotonicClock        $clock,
        SqliteRunnerFactory                    $runnerFactory,
        private readonly int                   $asideAfterFiles = SettingsRegistry::SCAN_FILE_NAME_INDEX_ASIDE_FILES,
    ) {
        $this->statements = $runnerFactory->createStatementRunner($mainDatabase->getDb(), $logger);
    }

    /**
     * Starts a walk: builds an index an earlier walk left set aside, because that walk ended
     * without building it.
     *
     * @return Result<bool> Whether the index was built.
     */
    public function beginWalk(): Result
    {
        $this->setAsideByThisWalk = false;

        return $this->rebuildIfSetAside();
    }

    /**
     * Sets the index aside before a write that takes the walk past the limit of new files.
     *
     * @param int $written The new files the walk has written so far.
     * @param int $writing The new files of the write about to start.
     */
    public function beforeNewFiles(int $written, int $writing): void
    {
        if ($this->setAsideByThisWalk || $written + $writing <= $this->asideAfterFiles) {
            return;
        }
        // Asked once a walk, so a walk whose index could not be set aside keeps its triggers.
        $this->setAsideByThisWalk = true;
        $dropped = $this->mediaWriteTransaction->run(function () use ($written): Result {
            if (!$this->indexExists()) {
                return Result::success('There is no index of the file names to set aside.', LogLevel::Debug);
            }
            foreach (self::TRIGGERS as $trigger) {
                /* sql-identifier: the trigger names are constants of this class */
                if ($this->mainDatabase->getDb()->exec('DROP TRIGGER IF EXISTS ' . $trigger) === false) {
                    return Result::databaseFailure('Could not set the index of the file names aside: ' . $this->mainDatabase->getDb()->lastErrorMsg());
                }
            }

            return Result::success(sprintf(
                'The index of the file names is set aside after %s, and is built once when the walk ends.',
                CountFormatter::withNoun($written, 'new file', 'new files'),
            ), LogLevel::Info);
        });
        $this->logOutcome($dropped, 'Could not set the index of the file names aside, so each new file still writes to it.');
    }

    /**
     * Ends a walk: builds the index this walk set aside.
     *
     * @return Result<bool> Whether the index was built.
     */
    public function endWalk(): Result
    {
        if (!$this->setAsideByThisWalk) {
            return Result::successWithBool(false);
        }
        $this->setAsideByThisWalk = false;

        return $this->rebuildIfSetAside();
    }

    /**
     * Builds the index and makes its triggers again when its insert trigger is missing, in one
     * transaction.
     *
     * @return Result<bool> Whether the index was built.
     */
    public function rebuildIfSetAside(): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$this->isSetAside()) {
            return Result::successWithBool(false)->withCategory($category);
        }
        $began = $this->clock->now();
        $built = $this->mediaWriteTransaction->run(function (): Result {
            // Asked again inside the transaction, so two that start together build it once.
            if (!$this->isSetAside()) {
                return Result::successWithBool(false);
            }
            $db = $this->mainDatabase->getDb();
            foreach ([GeneralSearchIndexSchema::rebuildSqlFor(GeneralSearchIndexSchema::FILE_NAMES), ...GeneralSearchIndexSchema::fileNameDdl()] as $sql) {
                /* sql-identifier: the rebuild command and the index's DDL are constants of GeneralSearchIndexSchema */
                if ($db->exec($sql) === false) {
                    return Result::databaseFailure('Could not build the index of the file names: ' . $db->lastErrorMsg());
                }
            }

            return Result::successWithBool(true);
        });
        if (!$built instanceof Result) {
            return Result::databaseFailure('Could not build the index of the file names, because its transaction failed. The next library scan builds it.', LogLevel::Warning)->withCategory($category);
        }
        if ($built->isFailure()) {
            return Result::databaseFailure($built->getMessage() . ' The next library scan builds it.', LogLevel::Warning)->withCategory($category);
        }
        if ($built->getValue() !== true) {
            return Result::successWithBool(false)->withCategory($category);
        }

        return Result::successWithBool(true, sprintf(
            NameMark::fromStars('The index of the file names was built in %s s, and the search of the *Media Table* reads it again.'),
            number_format($this->clock->now() - $began, 1),
        ), LogLevel::Info)->withCategory($category);
    }

    /** Whether the index exists and its insert trigger is missing. */
    public function isSetAside(): bool
    {
        return $this->indexExists() && !$this->schemaHolds('trigger', self::INSERT_TRIGGER);
    }

    private function indexExists(): bool
    {
        return $this->schemaHolds('table', GeneralSearchIndexSchema::FILE_NAMES);
    }

    /** Whether the schema holds the object. A question that fails counts as no, and is logged. */
    private function schemaHolds(string $type, string $name): bool
    {
        $held = $this->statements->exists(
            'SELECT 1 FROM sqlite_master WHERE type = :type AND name = :name',
            [':type' => [$type, SQLITE3_TEXT], ':name' => [$name, SQLITE3_TEXT]],
            'Ask the schema for the index of the file names',
            LogCategory::forClass(self::class),
        );
        if ($held->isFailure()) {
            $this->logger->warning($held->getMessage(), LogCategory::forClass(self::class));

            return false;
        }

        return $held->getValue() === true;
    }

    /** @param mixed $outcome What {@see MediaWriteTransaction::run()} returned. */
    private function logOutcome(mixed $outcome, string $whenTheTransactionFailed): void
    {
        if ($outcome instanceof Result) {
            $this->logger->log($outcome->getLogLevel(), $outcome->getMessage(), LogCategory::forClass(self::class));

            return;
        }
        $this->logger->warning($whenTheTransactionFailed, LogCategory::forClass(self::class));
    }
}
