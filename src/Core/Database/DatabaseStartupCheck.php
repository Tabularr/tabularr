<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;

/**
 * Decides at boot whether the main database and runtime.db may be opened.
 *
 * {@see \App\Kernel\Bootstrap} runs it before anything opens either file. A main database that
 * SQLite refuses stops the start with a {@see DatabaseUnavailable}. So does a missing or empty
 * one where {@see DatabaseOpenedRecord} says a database opened here before, or where runtime.db
 * holds tables, because an install that has been used would otherwise come up on a new, empty
 * library. Anywhere else the start builds the first database. runtime.db holds only what the
 * app can rebuild, so a damaged one is set aside and recreated without asking. Several
 * processes start at once, so that move holds {@see DatabaseRecoveryLock} and looks at the file
 * again first. A slower process would otherwise move aside the new file a faster one had
 * already built and opened.
 *
 * The answer also sets {@see MainDatabasePermit}, which keeps the rest of the process from
 * opening a database this check stopped at.
 */
final readonly class DatabaseStartupCheck
{
    public function __construct(
        private DatabaseFileInspector $inspector,
        private NewDatabaseConsent    $consent,
        private DatabaseOpenedRecord  $opened,
        private LoggerInterface       $logger,
        private ResultHandler         $resultHandler,
        private DatabaseRecoveryLock  $lock,
        private MainDatabasePermit    $permit,
        private DatabaseDamageMarker  $damageMarker,
        private SqliteIntegrityCheck  $integrityCheck,
    ) {}

    /** Inspects both files and returns why the start must stop, or null to go on. */
    public function run(string $mainPath, string $runtimePath): ?DatabaseUnavailable
    {
        $mayBuild = $this->mayBuild($runtimePath);
        $main = $this->inspector->inspect($mainPath);
        $unavailable = self::judgeMain($main, $mayBuild);
        if ($unavailable === null) {
            if ($main->state === DatabaseFileState::Usable) {
                $this->consent->clear();
                $this->opened->record($main->path);
            }
            $unavailable = $this->judgeRuntime($this->inspector->inspect($runtimePath));
        }

        if ($unavailable !== null) {
            $this->permit->refuse($unavailable->message());
        } elseif ($main->state === DatabaseFileState::Usable) {
            $this->permit->allowExisting();
        } else {
            $this->permit->allowNew();
        }

        return $unavailable;
    }

    /**
     * Looks at both files as {@see run()} does, and changes nothing on disk.
     *
     * The process that looks may not open the main database afterwards.
     */
    public function look(string $mainPath, string $runtimePath): DatabaseLook
    {
        $this->permit->refuse('The main database was not opened, because this command only looks at it.');

        $mayBuild = $this->mayBuild($runtimePath);
        $main = $this->inspector->inspectWithoutTrace($mainPath);
        $unavailable = self::judgeMain($main, $mayBuild);
        if ($unavailable === null) {
            $runtime = $this->inspector->inspectWithoutTrace($runtimePath);
            if ($runtime->state === DatabaseFileState::Unopenable) {
                $unavailable = new DatabaseUnavailable($runtime, offersChoices: false);
            }
        }

        return new DatabaseLook($main, $unavailable);
    }

    /**
     * Whether a missing or empty database may be built.
     *
     * runtime.db gets its tables only once the main database has been built, so one with tables
     * belonged to a main database that is gone, whatever became of the record. A damaged one
     * belonged to one too. It is read before the main file is looked at. Another process of the
     * same start may finish the build in between, and its file is then seen.
     */
    private function mayBuild(string $runtimePath): bool
    {
        if ($this->consent->granted()) {
            return true;
        }
        if ($this->opened->exists()) {
            return false;
        }
        $runtime = $this->inspector->inspectWithoutTrace($runtimePath)->state;

        return $runtime === DatabaseFileState::Missing || $runtime === DatabaseFileState::Empty;
    }

    private static function judgeMain(DatabaseFileInspection $main, bool $mayBuild): ?DatabaseUnavailable
    {
        if ($main->state === DatabaseFileState::Usable) {
            return null;
        }

        if ($main->state === DatabaseFileState::Missing || $main->state === DatabaseFileState::Empty) {
            return $mayBuild ? null : new DatabaseUnavailable($main, offersChoices: true);
        }

        return new DatabaseUnavailable($main, offersChoices: $main->state->isUnreadable());
    }

    /** Sets a damaged runtime.db aside so the boot recreates it, and stops only when it cannot. */
    private function judgeRuntime(DatabaseFileInspection $runtime): ?DatabaseUnavailable
    {
        if ($runtime->state === DatabaseFileState::Unopenable) {
            return new DatabaseUnavailable($runtime, offersChoices: false);
        }
        if (!$runtime->state->isUnreadable()) {
            if ($this->damageNamesOnly($runtime->path)) {
                $this->lock->run(fn() => $this->setDamagedRuntimeAside($runtime->path));
            }

            return null;
        }

        return $this->lock->run(fn(): ?DatabaseUnavailable => $this->setRuntimeAside($runtime->path));
    }

    /** Whether the damage report names `$path` and no other file. */
    private function damageNamesOnly(string $path): bool
    {
        $files = $this->damageMarker->read()['databases'] ?? [];

        return count($files) === 1 && PathNormalizer::onDiskKey($files[0]) === PathNormalizer::onDiskKey($path);
    }

    /**
     * Checks a runtime.db the damage report names by itself, which opens but may be damaged
     * deeper in, and sets it aside when the check finds damage. The report goes once the check
     * answers, because a sound file was not the damaged one. A check that cannot run leaves the
     * report and the file, and the start goes on, because runtime.db that opens is still usable.
     *
     * Nothing happens while another process of Tabularr has the file open, such as the web
     * server while a task starts, because that process would go on writing into the file set
     * aside while every later process wrote into a new one. The report stays, and the start
     * after the last of them ends, which a restart is, sets the file aside.
     */
    private function setDamagedRuntimeAside(string $path): void
    {
        if (!$this->damageNamesOnly($path)) {
            return;
        }
        if (!$this->nothingElseHolds($path)) {
            $this->logger->info(LogText::name(basename($path)) . ' is damaged, but another process of Tabularr still has it open, so it is set aside at a start when nothing else holds it.', LogCategory::forClass(self::class));

            return;
        }
        $found = $this->integrityCheck->findDamageInFile($path)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return;
        }
        if ($found->getValue() === []) {
            $this->damageMarker->clear();
            $this->logger->info(LogText::name(basename($path)) . ' passed its integrity check at this start, so the damage report about it is cleared.', LogCategory::forClass(self::class));

            return;
        }
        $setAside = SqliteFileSwap::setAside($path)->log($this->resultHandler, __METHOD__);
        if ($setAside->isFailure()) {
            return;
        }
        $this->damageMarker->clear();
        $this->logger->warning(sprintf(
            '%s failed its integrity check: %s. Tabularr keeps only data it can rebuild there, so it set the file aside at %s and starts a new one.',
            LogText::name(basename($path)),
            implode('; ', $found->getValue()),
            $setAside->getValue(),
        ), LogCategory::forClass(self::class));
    }

    /**
     * Whether no other connection has the file at `$path` open.
     *
     * runtime.db runs in WAL mode, and leaving WAL mode needs the file to itself, so a switch to
     * rollback mode that SQLite refuses or answers with another mode says that someone else has
     * it open. It asks once and does not wait. The next open turns WAL on again. A file that
     * cannot be opened for this counts as held, so it stays where it is.
     */
    private function nothingElseHolds(string $path): bool
    {
        try {
            $db = new SqliteConnection($path, SQLITE3_OPEN_READWRITE);
        } catch (\Exception $e) {
            $this->logger->info(LogText::name(basename($path)) . ' could not be opened to see whether another process holds it: ' . $e->getMessage(), LogCategory::forClass(self::class));

            return false;
        }
        try {
            $db->busyTimeout(0);
            $mode = $db->querySingle('PRAGMA journal_mode = DELETE');

            return is_string($mode) && strtolower($mode) === 'delete';
        } finally {
            $db->close();
        }
    }

    /** Sets runtime.db aside when it is still unreadable now that this process holds the lock. */
    private function setRuntimeAside(string $path): ?DatabaseUnavailable
    {
        $runtime = $this->inspector->inspect($path);
        if ($runtime->state === DatabaseFileState::Unopenable) {
            return new DatabaseUnavailable($runtime, offersChoices: false);
        }
        if (!$runtime->state->isUnreadable()) {
            return null;
        }

        $setAside = SqliteFileSwap::setAside($runtime->path)->log($this->resultHandler, __METHOD__);
        if ($setAside->isFailure()) {
            return new DatabaseUnavailable($runtime, offersChoices: false);
        }

        $this->logger->warning(sprintf(
            '%s Tabularr keeps only data it can rebuild there, so it set the file aside at %s and starts a new one.',
            $runtime->summary(),
            $setAside->getValue(),
        ), LogCategory::forClass(self::class));

        return null;
    }
}
