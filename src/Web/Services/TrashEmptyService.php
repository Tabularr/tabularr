<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Files\WritePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashLocations;
use App\Library\Cleanup\TrashSurvey;
use App\Library\Cleanup\TrashSurveyAnswer;
use App\Library\Files\TrashCopyRepository;
use App\Library\Files\TrashLedgerCopies;
use App\Library\Files\TrashLedgerQuery;
use App\Library\Files\TrashLedgerSource;
use App\Library\Files\TrashRemovalReason;

/**
 * What a Delete on Settings, Trash asks before and after its job: how many copies it would
 * delete, which stayed because their trash folder is not reachable, and the Forget that clears
 * those. Every question about a trash folder goes through {@see TrashSurvey}, so no request
 * waits on a silent share. The delete itself runs in a job, through
 * {@see \App\Tasks\System\TrashEmptyLauncher}.
 */
class TrashEmptyService
{
    public function __construct(
        private readonly TrashLedgerCopies $ledger,
        private readonly TrashCopyRepository $trashCopies,
        private readonly TrashLocations $locations,
        private readonly TrashSurvey $survey,
        private readonly ResultHandler $resultHandler,
        private readonly WritePolicy $writePolicy,
    ) {}

    /**
     * How many matching copies a Delete would remove, and their recorded size. A copy whose
     * folder is not reachable, or whose folder Library Access makes read only, is not counted.
     * One whose folder is gone counts with no bytes, because its record is cleared and no space
     * is freed. Library Access judges a folder by its spelling, so it touches no trash folder.
     *
     * @param list<string>|null $selectedKeys
     * @return Result<array{count: int, bytes: int}>
     */
    public function count(string $search, TrashLedgerSource $source, string $taskKey = '', ?array $selectedKeys = null): Result
    {
        $surveyed = $this->surveyed($search, $source, $taskKey, $selectedKeys);
        if ($surveyed->isFailure()) {
            return $surveyed;
        }
        $paths = [];
        $writable = [];
        foreach ($surveyed->getValue() as ['copy' => $copy, 'path' => $path, 'key' => $key, 'answer' => $answer]) {
            if ($answer === null || self::unreachable($answer, $key)) {
                continue;
            }
            $root = (string) $this->locations->rootOf($path);
            $writable[PathNormalizer::onDiskKey($root)] ??= $this->writePolicy->verdictFor($root)->allowed;
            if (!$writable[PathNormalizer::onDiskKey($root)]) {
                continue;
            }
            // A path both ledgers hold counts once. A backup copy recorded without its size
            // contributes no bytes.
            $paths[PathNormalizer::onDiskKey($path)] ??= $answer->isGone() ? 0 : max(0, Cast::toInt($copy['file_size'] ?? 0));
        }

        return Result::successWithArray(['count' => count($paths), 'bytes' => array_sum($paths)], 'Trash copies counted.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The matching copies whose trash folder is not reachable now, and those folders, and the
     * copies missing with no recorded volume, which a Delete that left copies offers to forget.
     * A copy whose folder gave no answer within the survey's patience is counted in `silent`
     * apart, because Forget leaves it.
     *
     * @param list<string>|null $selectedKeys
     * @return Result<array{offline: int, offline_folders: list<string>, unrecorded: int, silent: int}>
     */
    public function offline(string $search, TrashLedgerSource $source, string $taskKey = '', ?array $selectedKeys = null): Result
    {
        $surveyed = $this->surveyed($search, $source, $taskKey, $selectedKeys);
        if ($surveyed->isFailure()) {
            return $surveyed;
        }
        $offline = 0;
        $unrecorded = 0;
        $silent = 0;
        $folders = [];
        foreach ($surveyed->getValue() as ['path' => $path, 'key' => $key, 'answer' => $answer]) {
            if ($answer === null || !self::unreachable($answer, $key)) {
                continue;
            }
            if (self::unanswered($answer, $key)) {
                $silent++;
                continue;
            }
            if ($answer->isPresent()) {
                $unrecorded++;
                continue;
            }
            $offline++;
            $folder = (string) $this->locations->rootOf($path);
            $folders[PathNormalizer::onDiskKey($folder)] = $folder;
        }

        return Result::successWithArray(['offline' => $offline, 'offline_folders' => array_values($folders), 'unrecorded' => $unrecorded, 'silent' => $silent], 'Offline trash copies counted.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Forgets the matching copies whose trash folder is not reachable, and those missing with no
     * recorded volume, and touches no disk.
     *
     * It is for a drive or share gone for good, whose copies Delete leaves offline. A deleted
     * file's entry is marked `forgotten` and stays as the record that the file was trashed, and
     * a backup copy's row goes. A copy that answers as a file, or whose root answers on its own
     * volume, is counted in `reachable` and left for Delete, because forgetting it would leave
     * its bytes in a trash nothing tracks. A copy whose folder gave no answer within the survey's
     * patience is counted in `silent` and left, because a share slow to wake answers again with
     * the copy on it. A copy under no recognized root is left too.
     *
     * @param list<string>|null $selectedKeys
     * @return Result<array{forgotten: int, reachable: int, silent: int}>
     */
    public function forget(string $search, TrashLedgerSource $source, string $taskKey = '', ?array $selectedKeys = null): Result
    {
        $surveyed = $this->surveyed($search, $source, $taskKey, $selectedKeys);
        if ($surveyed->isFailure()) {
            return $surveyed;
        }

        $entries = [];
        $backups = [];
        $reachable = 0;
        $silent = 0;
        foreach ($surveyed->getValue() as ['copy' => $copy, 'key' => $key, 'answer' => $answer]) {
            $id = Cast::toInt($copy['row_id'] ?? 0);
            if ($id < 1 || $answer === null) {
                continue;
            }
            if (!self::unreachable($answer, $key)) {
                $reachable++;
                continue;
            }
            if (self::unanswered($answer, $key)) {
                $silent++;
                continue;
            }
            if (Cast::toString($copy['kind'] ?? '') === TrashLedgerQuery::KIND_COPY) {
                $backups[] = $id;
            } else {
                $entries[] = $id;
            }
        }

        foreach ($entries as $id) {
            $mark = $this->ledger->markCopyRemoved($id, TrashRemovalReason::FORGOTTEN);
            $this->resultHandler->log($mark, __METHOD__);
            if ($mark->isFailure()) {
                return Result::databaseFailure($mark->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
        }
        if ($backups !== []) {
            $cleared = $this->trashCopies->delete($backups);
            $this->resultHandler->log($cleared, __METHOD__);
            if ($cleared->isFailure()) {
                return Result::databaseFailure($cleared->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
        }

        $forgotten = count($entries) + count($backups);
        return Result::successWithArray(
            ['forgotten' => $forgotten, 'reachable' => $reachable, 'silent' => $silent],
            sprintf('Forgot %d trash copies whose folder is not reachable, and left %d whose folder is and %d whose folder did not answer.', $forgotten, $reachable, $silent),
            $forgotten > 0 ? LogLevel::Notice : LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the copy at `$key` cannot be judged now. A copy with a recorded volume follows
     * its root, unless the root answers from another volume, where each copy was checked. A
     * copy with none was asked about itself, and is not reachable when it answered as missing,
     * because another disk may answer there.
     */
    private static function unreachable(TrashSurveyAnswer $answer, string $key): bool
    {
        return $answer->volumeRecorded && !$answer->isElsewhere() ? $answer->isUnreachable() : $answer->copyUnreachable($key);
    }

    /**
     * Whether nothing answered about a copy {@see unreachable()} found not reachable: its root
     * gave no answer within the survey's patience, or stopped answering before it reached the
     * copy.
     */
    private static function unanswered(TrashSurveyAnswer $answer, string $key): bool
    {
        return $answer->isSilent() || (($answer->isPresent() || $answer->isElsewhere()) && $answer->copyPresent($key) === null);
    }

    /**
     * The matching copies, each with its path, its row key and what the survey of its trash
     * root answered. One child asks about each root and volume, however many copies it holds.
     * Under a present root only a copy with no recorded volume is checked by itself, and under a
     * root that answers from another volume every copy is. A copy under no recognized root has
     * no path and no answer.
     *
     * @param list<string>|null $selectedKeys
     * @return Result<list<array{copy: array<string, mixed>, path: string, key: string, answer: TrashSurveyAnswer|null}>>
     */
    private function surveyed(string $search, TrashLedgerSource $source, string $taskKey, ?array $selectedKeys): Result
    {
        $copies = $this->ledger->activeCopies($search, $source, $taskKey, $selectedKeys);
        $this->resultHandler->log($copies, __METHOD__);
        if ($copies->isFailure()) {
            return Result::databaseFailure($copies->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $questions = [];
        $rows = [];
        foreach ($copies->getValue() as $copy) {
            $path = $this->locations->recordedPath(Cast::toString($copy['trash_path'] ?? ''));
            $root = $path === null ? null : $this->locations->rootOf($path);
            $copyKey = (Cast::toString($copy['kind'] ?? '') === TrashLedgerQuery::KIND_COPY ? TrashLedgerQuery::KIND_COPY : TrashLedgerQuery::KIND_FILE)
                . ':' . Cast::toInt($copy['row_id'] ?? 0);
            if ($path === null || $root === null) {
                $rows[] = ['copy' => $copy, 'path' => '', 'key' => $copyKey, 'question' => null];
                continue;
            }
            $volume = Cast::toString($copy['trash_volume'] ?? '');
            $key = PathNormalizer::onDiskKey($root) . "\n" . $volume;
            $questions[$key] ??= ['root' => $root, 'volume' => $volume === '' ? null : $volume, 'paths' => [], 'check' => $volume === ''];
            $questions[$key]['paths'][$copyKey] = $path;
            $rows[] = ['copy' => $copy, 'path' => $path, 'key' => $copyKey, 'question' => $key];
        }
        $answers = $questions === [] ? [] : $this->survey->ask($questions);

        $surveyed = [];
        foreach ($rows as $row) {
            $surveyed[] = [
                'copy' => $row['copy'],
                'path' => $row['path'],
                'key' => $row['key'],
                'answer' => $row['question'] === null ? null : ($answers[$row['question']] ?? null),
            ];
        }

        return Result::successWithArray($surveyed, 'Trash roots surveyed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
