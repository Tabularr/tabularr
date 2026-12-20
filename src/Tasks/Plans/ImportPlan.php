<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;

/**
 * Plan for the Import Files task: bring files that are outside the library in, by moving
 * or by copying them, each to a destination the authoring endpoint computed.
 *
 * ```jsonc
 * { "version": 1, "mode": "copy",
 *   "destination_dir": "D:/Media/Movies",
 *   "entries": [
 *     { "path": "C:/Downloads/A.mkv",        "new_path": "D:/Media/Movies/A.mkv" },
 *     { "path": "C:/Downloads/Set/B/C.mkv",  "new_path": "D:/Media/Movies/Set/B/C.mkv" }
 *   ],
 *   "waiting_since": 1762700000, "wait_round": 2 }
 * ```
 *
 * `mode` is part of the plan rather than an option, because it changes what happens to the
 * user's source files and must stay visible in `job_inputs.plan_json` for as long as the job row
 * lives. An option resolves through five tiers: the engine baseline, `tasks.default_*`, the
 * `#[Task]` defaults, a preset and the per-run value. A task-specific key that reached the
 * task through any tier but the last would decide move against copy on the user's behalf,
 * and that question has no safe default.
 *
 * `destination_dir` is carried alongside the per-entry `new_path` values it was used to
 * compute. The entry is the source of truth for where a file lands, while
 * `destination_dir` is what the task validates against a library root and what a person
 * reads first in a persisted plan. The task re-checks that every entry lands under it, and
 * a plan whose entries wander outside their own declared destination is rejected rather
 * than performed.
 *
 * `waiting_since` and `wait_round` are present only on an import that waits for files still
 * being written. The first is the Unix time the wait began, and the second counts the runs
 * that found a file still busy. {@see \App\Tasks\User\Manage\ImportLauncher} reads both to
 * space the next attempt and to stop waiting.
 */
final readonly class ImportPlan implements PlanInterface
{
    public const string MODE_MOVE = 'move';
    public const string MODE_COPY = 'copy';

    /** @param list<ImportEntry> $entries */
    private function __construct(
        public string $destinationDir,
        public string $mode,
        private array $entries,
        public ?int $waitingSince = null,
        public int $waitRound = 0,
    ) {}

    #[\Override]
    public static function fromArray(array $raw): Result
    {
        $versionResult = PlanValidation::requireVersion($raw);
        if ($versionResult->isFailure()) {
            return Result::invalidArgumentFailure($versionResult->getMessage(), LogLevel::Notice);
        }

        $destinationDir = trim(Cast::toString($raw['destination_dir'] ?? ''));
        if ($destinationDir === '') {
            return Result::invalidArgumentFailure('Choose a destination folder.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $mode = trim(Cast::toString($raw['mode'] ?? ''));
        if ($mode !== self::MODE_MOVE && $mode !== self::MODE_COPY) {
            // No default. See the class docblock: guessing here decides whether the user's
            // originals survive.
            return Result::invalidArgumentFailure(
                sprintf('mode must be "%s" or "%s".', self::MODE_MOVE, self::MODE_COPY),
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $entriesResult = PlanValidation::requireEntries($raw);
        if ($entriesResult->isFailure()) {
            return Result::invalidArgumentFailure($entriesResult->getMessage(), LogLevel::Notice);
        }

        $entries = [];
        foreach ($entriesResult->getValue() as $rawEntry) {
            $path = Cast::toString($rawEntry['path'] ?? '');
            if (PathNormalizer::isBlank($path)) {
                return Result::invalidArgumentFailure('An entry has an empty path.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }

            $newPath = Cast::toString($rawEntry['new_path'] ?? '');
            if (PathNormalizer::isBlank($newPath)) {
                return Result::invalidArgumentFailure(
                    'Entry ' . LogText::path($path) . ' has no new_path. An import states every '
                    . 'destination explicitly so a dropped folder keeps its subtree.',
                    LogLevel::Notice,
                )->withCategory(LogCategory::forClass(self::class));
            }

            $entries[] = new ImportEntry($path, $newPath);
        }

        $waitingSince = isset($raw['waiting_since']) ? Cast::toInt($raw['waiting_since']) : null;

        return Result::successWithObject(
            new self($destinationDir, $mode, $entries, $waitingSince, max(0, Cast::toInt($raw['wait_round'] ?? 0))),
            'Plan validated.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The raw plan for the same import over `$entries` alone, waiting since `$waitingSince`
     * and in round `$waitRound`. It is what a launch takes, so it round-trips through
     * {@see fromArray()}.
     *
     * @param list<ImportEntry> $entries
     * @return array<string, mixed>
     */
    public function toWaitingArray(array $entries, int $waitingSince, int $waitRound): array
    {
        return [
            'version'         => 1,
            'mode'            => $this->mode,
            'destination_dir' => $this->destinationDir,
            'entries'         => array_map(
                static fn(ImportEntry $e): array => ['path' => $e->path, 'new_path' => $e->newPath],
                $entries,
            ),
            'waiting_since'   => $waitingSince,
            'wait_round'      => $waitRound,
        ];
    }

    public function isMove(): bool
    {
        return $this->mode === self::MODE_MOVE;
    }

    #[\Override]
    public function targetPaths(): array
    {
        return array_map(static fn(ImportEntry $e): string => $e->path, $this->entries);
    }

    /** @return list<ImportEntry> */
    #[\Override]
    public function entries(): array
    {
        return $this->entries;
    }
}
