<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Utils\NameMark;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashEmptier;
use App\Library\Files\TrashLedgerSource;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskRunOptions;
use Override;

/**
 * Deletes the trash copies a Delete on Settings, Trash names, through {@see TrashEmptier}, and
 * queues the directory measurement when it deleted a file. It runs as a job, and a child of its
 * own opens each trash folder, so neither the request that launched it nor this worker waits on
 * a share that went silent. Copies that stayed end the run as completed with errors, and its
 * closing sentence says why.
 */
final class TrashEmptySystemTask implements ExecutableTask
{
    public function __construct(
        private readonly TrashEmptier $emptier,
        private readonly TrashEmptyLauncher $launcher,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly TaskOptionApplier $optionApplier,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        $applied = $this->optionApplier->apply([], $context->getConfig())->log($this->resultHandler, __METHOD__);
        if ($applied->isFailure()) {
            return $applied;
        }
        if (TrashLedgerSource::tryFrom($this->option('trash_source', SettingsRegistry::SYSTEM_TRASH_EMPTY_SOURCE)) === null) {
            return Result::invalidArgumentFailure(NameMark::fromStars('*Empty Trash* names an unknown source.'), LogLevel::Error);
        }

        return $this->selection() === false
            ? Result::invalidArgumentFailure(NameMark::fromStars('*Empty Trash* needs its selected rows as a JSON list of row keys.'), LogLevel::Error)
            : Result::success();
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $applied = $this->optionApplier->apply([], $context->getConfig())->log($this->resultHandler, __METHOD__);
        if ($applied->isFailure()) {
            return $applied;
        }
        $selection = $this->selection();
        if ($selection === false) {
            return Result::invalidArgumentFailure(NameMark::fromStars('*Empty Trash* needs its selected rows as a JSON list of row keys.'), LogLevel::Error);
        }

        $emptied = $this->emptier->empty(
            $this->option('trash_search', SettingsRegistry::SYSTEM_TRASH_EMPTY_SEARCH),
            TrashLedgerSource::tryFrom($this->option('trash_source', SettingsRegistry::SYSTEM_TRASH_EMPTY_SOURCE)) ?? TrashLedgerSource::All,
            $this->option('trash_task', SettingsRegistry::SYSTEM_TRASH_EMPTY_TASK),
            $selection,
        )->log($this->resultHandler, __METHOD__);
        if ($emptied->isFailure()) {
            return $emptied;
        }
        /** @var array{deleted: int, missing: int, outside: int, failed: int, offline: int, read_only: int, unrecorded: int, offline_folders: list<string>} $counts */
        $counts = $emptied->getValue();

        // A pass that deleted nothing freed no space. The measurement waits for every trash
        // folder to answer, so after a pass that found its share silent it would only wait.
        if ($counts['deleted'] > 0) {
            $measured = $this->launcher->measure();
            if ($measured->isFailureOrNoOp()) {
                $this->logger->warning(NameMark::fromStars('The folder measurement after *Empty Trash* could not be queued: ') . $measured->getMessage(), LogCategory::forClass(self::class));
            }
        }

        $stayed = $counts['offline'] + $counts['unrecorded'] + $counts['read_only'] + $counts['failed'] + $counts['outside'] > 0;
        // The files deleted of those the run met are its count, which the results bar shows, and
        // the line says what became of the rest.
        $whole = $counts['deleted'] + $counts['missing'] + $counts['offline'] + $counts['unrecorded'] + $counts['read_only'] + $counts['outside'] + $counts['failed'];
        $outcome = new SystemTaskOutcome(self::sentence($counts), withErrors: $stayed, count: new SystemTaskCount($counts['deleted'], $whole, 'file', 'files', 'deleted', $counts['failed']));

        return Result::successWithObject($outcome, $outcome->terminalMessage(), LogLevel::Verbose);
    }

    /**
     * The closing sentence for one pass, which the Trash page shows when the job ends.
     *
     * @param array{deleted: int, missing: int, outside: int, failed: int, offline: int, read_only: int, unrecorded: int, offline_folders: list<string>} $counts
     */
    public static function sentence(array $counts): string
    {
        $parts = [];
        if ($counts['missing'] > 0) {
            $parts[] = sprintf('%s already missing, and %s no longer listed.', self::files($counts['missing'], 'was', 'were'), $counts['missing'] === 1 ? 'is' : 'are');
        }
        if ($counts['offline'] > 0) {
            $parts[] = sprintf(
                '%s in the trash, because %s %s not reachable.',
                self::files($counts['offline'], 'stays', 'stay'),
                implode(', ', $counts['offline_folders']),
                count($counts['offline_folders']) === 1 ? 'is' : 'are',
            );
        }
        if ($counts['unrecorded'] > 0) {
            $parts[] = sprintf(
                '%s not found and %s listed, because no record says which drive %s on.',
                self::files($counts['unrecorded'], 'was', 'were'),
                $counts['unrecorded'] === 1 ? 'stays' : 'stay',
                $counts['unrecorded'] === 1 ? 'it was' : 'they were',
            );
        }
        if ($counts['read_only'] > 0) {
            $parts[] = sprintf('%s in the trash, because library access is read only.', self::files($counts['read_only'], 'stays', 'stay'));
        }
        if ($counts['outside'] > 0) {
            $parts[] = sprintf('%s skipped, because the recorded path is outside every trash folder.', self::files($counts['outside'], 'was', 'were'));
        }
        if ($counts['failed'] > 0) {
            $parts[] = 'The log says what went wrong.';
        }

        return implode(' ', $parts);
    }

    /**
     * A count with the verb that follows, as "1 was" or "3 stay", which names no noun, because the
     * results bar counts the files and the line says what became of some of them.
     */
    private static function files(int $count, string $singular, string $plural): string
    {
        return CountFormatter::format($count) . ' ' . CountFormatter::noun($count, $singular, $plural);
    }

    /** A text option, or its registry default. */
    private function option(string $key, string $default): string
    {
        return trim(Cast::toString($this->taskRunOptions->get($key, $default)));
    }

    /**
     * The checked rows, null when the launch named none, or false when the option is not a list
     * of row keys.
     *
     * @return list<string>|false|null
     */
    private function selection(): array|false|null
    {
        $raw = $this->option('trash_selection', SettingsRegistry::SYSTEM_TRASH_EMPTY_SELECTION);
        if ($raw === '') {
            return null;
        }
        $keys = Json::decodeValue($raw, $error, false);
        if (!is_array($keys) || !array_is_list($keys)) {
            return false;
        }
        $selected = [];
        foreach ($keys as $key) {
            if (!is_string($key) || preg_match('/^(?:file|copy):[1-9]\d{0,18}$/', $key) !== 1) {
                return false;
            }
            $selected[] = $key;
        }

        return $selected;
    }
}
