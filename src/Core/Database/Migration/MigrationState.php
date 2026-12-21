<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Config\AppDataRoot;
use App\Core\Logging\BootError;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\StoredJsonProblem;

/**
 * The schema migration's state, held in a file rather than in a row.
 *
 * That choice is the design. Everything that needs to know whether a migration is running or has
 * failed cannot trust the database: the kernel gate decides before it lets a request touch a
 * part-migrated schema, the status endpoint the progress page polls answers while the migration
 * holds the writer lock, and in worker mode the check happens before the container is built at
 * all. A `migrations` table would have to be read through the connection whose schema is
 * mid-change.
 *
 * Writes are atomic, through a temp file in the same directory and then a `rename()`, so a
 * reader arriving mid-write sees the previous complete state rather than half a JSON document.
 * Nothing here throws, because a state file that cannot be written must not fail the migration it
 * only describes. The cost is bounded: an unwritable state file means the gate cannot see a
 * failure, which is the behavior without this file at all.
 */
final class MigrationState
{
    public const string FILE_NAME = AppDataRoot::MIGRATION_STATE;

    public function __construct(private readonly string $path) {}

    /**
     * The state file at the standard location, for a caller with no container.
     *
     * web/index.php needs it before {@see \App\Kernel\Bootstrap} has run, because the worker-mode
     * gate decides whether to boot at all.
     */
    public static function atDefaultPath(): self
    {
        return new self(AppDataRoot::runtimeDir() . '/' . self::FILE_NAME);
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * The last recorded state, or an idle snapshot when there is none.
     *
     * Content that is unreadable, truncated or nonsense also reads as idle, because the
     * alternative is an app that refuses to serve when a diagnostic file is corrupted, which
     * turns a cosmetic problem into an outage.
     */
    public function read(): MigrationSnapshot
    {
        if (!is_file($this->path)) {
            return MigrationSnapshot::idle();
        }

        $raw = @file_get_contents($this->path);
        if (!is_string($raw) || trim($raw) === '') {
            return MigrationSnapshot::idle();
        }

        $decoded = Json::decodeValue($raw, $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            BootError::log(StoredJsonProblem::file('Migration state', $this->path, $jsonError ?? 'Expected an array or object.', 'an idle migration snapshot'), 'json', 'DEBUG');
        }
        if (!is_array($decoded)) {
            return MigrationSnapshot::idle();
        }

        $status = MigrationStatus::tryFrom(Cast::toString($decoded['status'] ?? ''))
            ?? MigrationStatus::Idle;

        return new MigrationSnapshot(
            status: $status,
            fromVersion: Cast::toInt($decoded['fromVersion'] ?? 0),
            currentVersion: Cast::toInt($decoded['currentVersion'] ?? 0),
            targetVersion: Cast::toInt($decoded['targetVersion'] ?? 0),
            stepLabel: Cast::toString($decoded['stepLabel'] ?? ''),
            error: Cast::toString($decoded['error'] ?? ''),
            updatedAt: Cast::toInt($decoded['updatedAt'] ?? 0),
            oldestVersion: Cast::toInt($decoded['oldestVersion'] ?? 0),
            updateBackup: Cast::toString($decoded['updateBackup'] ?? ''),
            backupStep: Cast::toBool($decoded['backupStep'] ?? false),
            backupSkipped: Cast::toBool($decoded['backupSkipped'] ?? false),
            tries: Cast::toInt($decoded['tries'] ?? 0),
            previousVersion: Cast::toString($decoded['previousVersion'] ?? ''),
            lastTryError: Cast::toString($decoded['lastTryError'] ?? ''),
        );
    }

    /**
     * A migration has begun, so normal traffic is held. A null `$tries` or `$previousVersion` keeps
     * what the file holds for the same update, as every write of a running or failed update does,
     * because the web tier announces an update it hands off without knowing either. `$backupStep` says the run makes its
     * own backup first, which {@see MigrationSnapshot::$backupStep} counts as a step, and
     * `$backupSkipped` that it makes none because the data root holds throwaway data.
     *
     * @return Result<null>
     */
    public function markRunning(int $fromVersion, int $targetVersion, string $stepLabel = '', string $updateBackup = '', bool $backupStep = false, bool $backupSkipped = false, ?int $tries = null, ?string $previousVersion = null): Result
    {
        return $this->writeCarrying($tries, $previousVersion, new MigrationSnapshot(
            status: MigrationStatus::Running,
            fromVersion: $fromVersion,
            currentVersion: $fromVersion,
            targetVersion: $targetVersion,
            stepLabel: $stepLabel,
            updateBackup: $updateBackup,
            backupStep: $backupStep,
            backupSkipped: $backupSkipped,
        ));
    }

    /**
     * One step succeeded, so the header is stamped to $currentVersion.
     * @return Result<null>
     */
    public function markStepComplete(int $fromVersion, int $currentVersion, int $targetVersion, string $nextLabel = '', string $updateBackup = '', bool $backupStep = false, bool $backupSkipped = false): Result
    {
        // A step that finished is progress, so the next step starts its tries afresh.
        return $this->writeCarrying(1, null, new MigrationSnapshot(
            status: MigrationStatus::Running,
            fromVersion: $fromVersion,
            currentVersion: $currentVersion,
            targetVersion: $targetVersion,
            stepLabel: $nextLabel,
            updateBackup: $updateBackup,
            backupStep: $backupStep,
            backupSkipped: $backupSkipped,
        ));
    }

    /**
     * The database is current. It is written as an ordinary idle snapshot rather than deleted,
     * so a finished migration stays distinguishable from a database nothing ever ran against.
     * The progress page needs that transition to know when to reload.
     *
     * @return Result<null>
     */
    public function markComplete(int $version): Result
    {
        return $this->write(new MigrationSnapshot(
            status: MigrationStatus::Idle,
            fromVersion: $version,
            currentVersion: $version,
            targetVersion: $version,
        ));
    }

    /**
     * A step failed, so the database is part-migrated and the app does not serve normally.
     * @return Result<null>
     */
    public function markFailed(int $fromVersion, int $currentVersion, int $targetVersion, string $stepLabel, string $error, string $updateBackup = '', bool $backupStep = false, bool $backupSkipped = false): Result
    {
        return $this->writeCarrying(null, null, new MigrationSnapshot(
            status: MigrationStatus::Failed,
            fromVersion: $fromVersion,
            currentVersion: $currentVersion,
            targetVersion: $targetVersion,
            stepLabel: $stepLabel,
            error: $error,
            updateBackup: $updateBackup,
            backupStep: $backupStep,
            backupSkipped: $backupSkipped,
        ));
    }

    /**
     * The backup an update makes first could not be made, so no step ran and the app does not
     * serve. The run starts and stays at `$version`, because nothing was changed.
     *
     * @return Result<null>
     */
    public function markNotBackedUp(int $version, int $targetVersion, string $stepLabel, string $error): Result
    {
        return $this->writeCarrying(null, null, new MigrationSnapshot(
            status: MigrationStatus::NotBackedUp,
            fromVersion: $version,
            currentVersion: $version,
            targetVersion: $targetVersion,
            stepLabel: $stepLabel,
            error: $error,
        ));
    }

    /**
     * The database is older than `$oldestVersion`, so no step ran and the app does not serve.
     *
     * The run starts and stays at `$version`, because nothing was changed.
     *
     * @return Result<null>
     */
    public function markTooOld(int $version, int $oldestVersion, int $targetVersion): Result
    {
        return $this->write(new MigrationSnapshot(
            status: MigrationStatus::TooOld,
            fromVersion: $version,
            currentVersion: $version,
            targetVersion: $targetVersion,
            oldestVersion: $oldestVersion,
        ));
    }

    /**
     * The database comes from a newer release than `$targetVersion`, so no step ran and the
     * app does not serve. The run starts and stays at `$version`, because nothing was changed.
     *
     * @return Result<null>
     */
    public function markTooNew(int $version, int $targetVersion): Result
    {
        return $this->write(new MigrationSnapshot(
            status: MigrationStatus::TooNew,
            fromVersion: $version,
            currentVersion: $version,
            targetVersion: $targetVersion,
        ));
    }

    /**
     * The update failed {@see \App\Config\SettingsRegistry::MIGRATION_TRIES} times at one step,
     * so nothing starts it again until a person chooses Try Again. It keeps everything the failed
     * try recorded, the step, the backup, and the version to go back to, with `$error` as the
     * reason the last try gave.
     *
     * @return Result<null>
     */
    public function markStopped(MigrationSnapshot $last, string $error): Result
    {
        return $this->write(new MigrationSnapshot(
            status: MigrationStatus::Stopped,
            fromVersion: $last->fromVersion,
            currentVersion: $last->currentVersion,
            targetVersion: $last->targetVersion,
            stepLabel: $last->stepLabel,
            error: $error,
            updateBackup: $last->updateBackup,
            backupStep: $last->backupStep,
            backupSkipped: $last->backupSkipped,
            tries: $last->tries,
            previousVersion: $last->previousVersion,
        ));
    }

    /**
     * Starts the tries of a stopped update again, for a person who removed the cause, as Try Again
     * on its page does. The update is recorded as running with no try made, so the next request
     * starts the runner, and the bounded tries apply again. Anything but a stopped update is left
     * as it is, and false says so.
     */
    public function tryAgain(): bool
    {
        $last = $this->read();
        if ($last->status !== MigrationStatus::Stopped) {
            return false;
        }

        return $this->write(new MigrationSnapshot(
            status: MigrationStatus::Running,
            fromVersion: $last->fromVersion,
            currentVersion: $last->currentVersion,
            targetVersion: $last->targetVersion,
            stepLabel: $last->stepLabel,
            updateBackup: $last->updateBackup,
            backupStep: $last->backupStep,
            backupSkipped: $last->backupSkipped,
            tries: 0,
            previousVersion: $last->previousVersion,
        ))->isSuccess();
    }

    /**
     * Records the update of a database a restore just put in place, which starts from the backup
     * that was restored and makes no copy of its own, because that backup is already the copy of
     * everything the update changes. The restore on Settings, Backups hands its backup over the
     * same way, through {@see MigrationCoordinator::handOff()}, and the restores of the gate pages,
     * which run where no migrator is built, record it here. The update reads the backup from this
     * record as a retry reads the backup its failed try made, so it counts its tries afresh.
     *
     * A restored database at `$targetVersion` or newer has nothing to update, so the record is
     * cleared, and the next start opens it.
     *
     * @return Result<null>
     */
    public function startFromRestoredBackup(int $restoredVersion, int $targetVersion, string $backupPath): Result
    {
        if ($restoredVersion < 1 || $restoredVersion >= $targetVersion || $backupPath === '') {
            $this->clear();

            return Result::success('The restored database needs no update.', LogLevel::Debug);
        }

        return $this->writeCarrying(0, '', startsAnUpdate: true, snapshot: new MigrationSnapshot(
            status: MigrationStatus::Running,
            fromVersion: $restoredVersion,
            currentVersion: $restoredVersion,
            targetVersion: $targetVersion,
            stepLabel: '',
            updateBackup: $backupPath,
        ));
    }

    /**
     * Forgets the recorded failure, so the next boot may retry.
     *
     * The migrator never stamps `user_version` for a failed step, so the retry is the ordinary
     * boot path. This clears only the gate that would otherwise keep refusing requests before
     * boot reached the retry.
     */
    public function clear(): void
    {
        @unlink($this->path);
    }

    /**
     * Writes `$snapshot` with the tries and the version to go back to that the file holds for the
     * same update, wherever `$tries` or `$previousVersion` is null. A file of another update, or of
     * none, carries nothing. The reason the last try failed is the snapshot's own error when it
     * records a failure, and otherwise is carried while the tries at the same step go on, so a
     * first try, or a step that finished, which `$tries` of 1 says, starts without one.
     *
     * A try records the version it starts at, but the steps are counted from the version the
     * update started at, which the file holds, and from whether the update made its backup first,
     * so a step keeps the number its first try gave it while it is tried again, when the update
     * stops, and after Try Again. A try continues the update in the file when it starts between
     * that update's start and the version it reached. `$startsAnUpdate` says the snapshot begins
     * an update of its own, as a restore does, which counts from the version it restored.
     *
     * @return Result<null>
     */
    private function writeCarrying(?int $tries, ?string $previousVersion, MigrationSnapshot $snapshot, bool $startsAnUpdate = false): Result
    {
        $held = $this->read();
        $sameUpdate = $held->status !== MigrationStatus::Idle && $held->targetVersion === $snapshot->targetVersion;
        $same = $sameUpdate && ($tries === null || $tries > 1 || $previousVersion === null);
        $continues = $sameUpdate && !$startsAnUpdate
            && $held->fromVersion <= $snapshot->fromVersion && $snapshot->fromVersion <= $held->currentVersion;
        $failure = in_array($snapshot->status, [MigrationStatus::Failed, MigrationStatus::NotBackedUp], true) ? $snapshot->error : '';
        $lastTryError = $failure !== '' ? $failure : ($same && ($tries === null || $tries > 1) ? $held->lastTryError : '');

        return $this->write(new MigrationSnapshot(
            status: $snapshot->status,
            fromVersion: $continues ? $held->fromVersion : $snapshot->fromVersion,
            currentVersion: $snapshot->currentVersion,
            targetVersion: $snapshot->targetVersion,
            stepLabel: $snapshot->stepLabel,
            error: $snapshot->error,
            oldestVersion: $snapshot->oldestVersion,
            updateBackup: $snapshot->updateBackup,
            backupStep: $continues ? $held->backupStep : $snapshot->backupStep,
            backupSkipped: $snapshot->backupSkipped,
            tries: $tries ?? ($same ? $held->tries : 0),
            previousVersion: $previousVersion ?? ($same ? $held->previousVersion : ''),
            lastTryError: $lastTryError,
        ));
    }

    /** @return Result<null> */
    private function write(MigrationSnapshot $snapshot): Result
    {
        $payload = $snapshot->toArray();
        $payload['updatedAt'] = time();

        $encoded = Json::encodeValue($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($encoded === null) {
            return Result::invalidJsonFailure('Could not encode migration state for storage.');
        }

        $dir = dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, 0o777, true) && !is_dir($dir)) {
            return Result::fileSystemFailure('Could not create the migration state directory.');
        }

        // The temp file sits in the same directory as the target, so rename() stays within one
        // filesystem and is atomic. A temp file elsewhere would degrade to a copy and a delete,
        // reopening the torn-read window this exists to close.
        $temp = $this->path . '.' . getmypid() . '.tmp';
        if (@file_put_contents($temp, $encoded, LOCK_EX) !== false && @rename($temp, $this->path)) {
            return Result::success();
        }

        // The fallback is needed, because rename() fails on some directories. On a Windows 10
        // host, creating a file in `C:\Windows\Temp` and renaming it returns access denied with
        // code 5, with or without LOCK_EX, so the atomic path wrote nothing and the gate it
        // feeds would never have engaged on a machine like that.
        //
        // Writing in place gives up atomicity, which is the right trade. A reader can meet a
        // half-written file, and read() already treats unparseable content as idle, so the worst
        // case is one poll that learns nothing and tries again two seconds later. The
        // alternative, no state file at all, means a failed migration serves broken pages.
        @unlink($temp);
        if (@file_put_contents($this->path, $encoded, LOCK_EX) === false) {
            return Result::fileSystemFailure('Could not write migration state.');
        }
        return Result::success();
    }
}
