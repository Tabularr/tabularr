<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Core\Files\WritePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\TrashCopyRepository;
use App\Library\Files\TrashLedgerCopies;
use App\Library\Files\TrashLedgerQuery;
use App\Library\Files\TrashLedgerSource;
use App\Library\Files\TrashRemovalReason;

/**
 * Deletes the copies a Delete on Settings, Trash names, and only copies the two trash ledgers
 * record. It runs in a task worker, through {@see \App\Tasks\System\TrashEmptySystemTask}.
 *
 * It opens no trash path itself. {@see TrashSurvey::delete()} has a child judge each trash root
 * and delete its copies, and waits a bounded time for each, so a share that goes silent ends
 * the job instead of holding its worker for the mount's timeout.
 */
class TrashEmptier
{
    public function __construct(
        private readonly TrashLedgerCopies $ledger,
        private readonly TrashCopyRepository $trashCopies,
        private readonly TrashLocations $locations,
        private readonly WritePolicy $writePolicy,
        private readonly TrashSurvey $survey,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Deletes the matching copies from both ledgers. A deleted file's entry is marked and stays
     * as the record that the file was trashed. A backup copy's row goes with it.
     *
     * Each copy is judged by its own trash root and the volume it was trashed on. A copy whose
     * root does not answer, is missing and may come back, or stops answering during the pass
     * stays with its row, counted in `offline` with the root in `offline_folders`. Under a root
     * that answers from another volume than the recorded one, a copy found at its path is
     * deleted, and one that is not stays offline, because it may be on the volume that went away. A root under read-only library access is
     * counted in `read_only`. A root that is gone for good, or a copy missing from a root on
     * its recorded volume, counts as `missing` and its record is cleared. A copy missing from a
     * root whose volume was never recorded counts as `unrecorded` and stays, because a disk that
     * took another's place cannot be told apart, and Forget clears it.
     *
     * @param list<string>|null $selectedKeys
     * @return Result<array{deleted: int, missing: int, outside: int, failed: int, offline: int, read_only: int, unrecorded: int, offline_folders: list<string>}>
     */
    public function empty(string $search, TrashLedgerSource $source, string $taskKey = '', ?array $selectedKeys = null): Result
    {
        $copies = $this->ledger->activeCopies($search, $source, $taskKey, $selectedKeys);
        $this->resultHandler->log($copies, __METHOD__);
        if ($copies->isFailure()) {
            return Result::databaseFailure($copies->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $counts = ['deleted' => 0, 'missing' => 0, 'outside' => 0, 'failed' => 0, 'offline' => 0, 'read_only' => 0, 'unrecorded' => 0];
        $offlineFolders = [];
        $writable = [];
        $questions = [];
        $planned = [];
        foreach ($copies->getValue() as $copy) {
            $isBackup = Cast::toString($copy['kind'] ?? '') === TrashLedgerQuery::KIND_COPY;
            $id = Cast::toInt($copy['row_id'] ?? 0);
            $recorded = Cast::toString($copy['trash_path'] ?? '');
            if ($id < 1 || trim($recorded) === '') {
                $this->logger->warning('Refused invalid trash copy: ' . $recorded, LogCategory::forClass(self::class));
                $counts['failed']++;
                continue;
            }
            // A bare name from an old run names no one file, so a backup copy holding one is a
            // failure to report. A deleted file's path is always absolute, so it is simply
            // somewhere this install no longer recognizes.
            $path = $this->locations->recordedPath($recorded);
            $root = $path === null ? null : $this->locations->rootOf($path);
            if ($path === null || $root === null) {
                $this->logger->warning('Refused a trash copy recorded outside a recognized root: ' . $recorded, LogCategory::forClass(self::class));
                $counts[$isBackup ? 'failed' : 'outside']++;
                continue;
            }
            $rootKey = PathNormalizer::onDiskKey($root);
            if (!array_key_exists($rootKey, $writable)) {
                $verdict = $this->writePolicy->verdictFor($root);
                $writable[$rootKey] = $verdict->allowed;
                if (!$verdict->allowed) {
                    $this->logger->notice($verdict->message, LogCategory::forClass(self::class));
                }
            }
            if (!$writable[$rootKey]) {
                $counts['read_only']++;
                continue;
            }
            $volume = self::volumeOf($copy);
            $questionKey = $rootKey . "\n" . ($volume ?? '');
            $copyKey = ($isBackup ? TrashLedgerQuery::KIND_COPY : TrashLedgerQuery::KIND_FILE) . ':' . $id;
            $questions[$questionKey] ??= ['root' => $root, 'volume' => $volume, 'paths' => []];
            $questions[$questionKey]['paths'][$copyKey] = $path;
            $planned[] = ['id' => $id, 'backup' => $isBackup, 'root' => $root, 'path' => $path, 'question' => $questionKey, 'key' => $copyKey];
        }

        $answers = $questions === [] ? [] : $this->survey->delete($questions);
        $goneBackups = [];
        $marks = [];
        foreach ($planned as $copy) {
            $answer = $answers[$copy['question']] ?? null;
            $verdict = self::verdict($answer, $copy['key']);
            if ($verdict === 'unrecorded') {
                $counts['unrecorded']++;
                continue;
            }
            if ($verdict === 'offline') {
                $counts['offline']++;
                $offlineFolders[PathNormalizer::onDiskKey($copy['root'])] = $copy['root'];
                continue;
            }
            if ($verdict === TrashSurveyAnswer::OUTSIDE || $verdict === TrashSurveyAnswer::REFUSED || $verdict === TrashSurveyAnswer::FAILED) {
                $this->logger->warning(match ($verdict) {
                    TrashSurveyAnswer::OUTSIDE => 'Refused trash copy outside its root: ',
                    TrashSurveyAnswer::REFUSED => 'Refused trash copy that is a link or not a regular file: ',
                    default => 'Could not empty trash copy: ',
                } . LogText::path($copy['path']), LogCategory::forClass(self::class));
                $counts[$verdict === TrashSurveyAnswer::OUTSIDE && !$copy['backup'] ? 'outside' : 'failed']++;
                continue;
            }
            $counts[$verdict === TrashSurveyAnswer::DELETED ? 'deleted' : 'missing']++;
            if ($copy['backup']) {
                $goneBackups[] = $copy['id'];
                continue;
            }
            $marks[] = [$copy['id'], $verdict === TrashSurveyAnswer::DELETED ? TrashRemovalReason::EMPTIED : TrashRemovalReason::MISSING];
        }

        foreach ($marks as [$id, $reason]) {
            $mark = $this->ledger->markCopyRemoved($id, $reason);
            $this->resultHandler->log($mark, __METHOD__);
            if ($mark->isFailure()) {
                return Result::databaseFailure($mark->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
        }
        if ($goneBackups !== []) {
            $cleared = $this->trashCopies->delete($goneBackups);
            $this->resultHandler->log($cleared, __METHOD__);
            if ($cleared->isFailure()) {
                return Result::databaseFailure($cleared->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
        }
        foreach ($answers as $answer) {
            if ($answer->isGone()) {
                $this->logger->notice('A trash folder is gone and no library or setting names it. Its copies are recorded as missing.', LogCategory::forClass(self::class));
                break;
            }
        }

        return Result::successWithArray(
            $counts + ['offline_folders' => array_values($offlineFolders)],
            'Trash emptying completed.',
            LogLevel::Notice,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What happened to one copy: one of {@see TrashSurveyAnswer::OUTCOMES} except a missing
     * copy that cannot be concluded gone, `offline` when its root did not answer or stopped
     * before it, and `unrecorded` when it is missing and its volume was never recorded.
     */
    private static function verdict(?TrashSurveyAnswer $answer, string $key): string
    {
        if ($answer === null || $answer->isUnreachable()) {
            return 'offline';
        }
        if ($answer->isGone()) {
            return TrashSurveyAnswer::MISSING;
        }
        $outcome = $answer->outcome($key);
        if ($outcome === null) {
            return 'offline';
        }

        return $outcome === TrashSurveyAnswer::MISSING && !$answer->volumeRecorded ? 'unrecorded' : $outcome;
    }

    /**
     * The volume a ledger row's copy was trashed on, or null for a row older than that record.
     *
     * @param array<string, mixed> $copy
     */
    private static function volumeOf(array $copy): ?string
    {
        $volume = Cast::toString($copy['trash_volume'] ?? '');

        return $volume === '' ? null : $volume;
    }
}
