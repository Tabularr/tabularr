<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Core\Files\NfoWriteGate;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Nfo\Storage\NfoFileRepository;
use App\Scheduling\Models\ScheduleCadence;
use App\Scheduling\ScheduleClock;
use App\Scheduling\ScheduleRepository;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Metadata\WriteNfoFiles;

/**
 * The schedule Write NFO Files offers once Tabularr has written files: a run of Rewrite Own Files Only on
 * the 15th of each month over the libraries that hold them, which keeps the providers' text in them
 * current. The 15th keeps it half a month from Deep Scan & Update on the 1st. Nothing runs until a person
 * adds it, and nothing is offered or added while Allow Tabularr to Write NFO Files is off. See
 * docs/NFO_FILES.md "Keeping files current".
 */
class NfoScheduleOffer
{
    public const string SCHEDULE_NAME = 'Keep NFO Files Current';
    public const string PRESET_NAME = 'Rewrite Own Files';
    /** The day of the month it runs on. */
    public const string MONTH_DAY = '15';
    public const string TIME = '03:00';

    public function __construct(
        private readonly NfoFileRepository $nfoFiles,
        private readonly LibraryRegistry $libraries,
        private readonly ScheduleRepository $schedules,
        private readonly TaskPresetRepository $presets,
        private readonly TaskRegistry $taskRegistry,
        private readonly ScheduleClock $clock,
        private readonly ResultHandler $resultHandler,
        private readonly Config $config,
    ) {}

    /** Whether to offer it: Tabularr may write NFO files, it wrote some, and no schedule of the task exists. */
    public function isOffered(): bool
    {
        if (!NfoWriteGate::isOpen($this->config)) {
            return false;
        }
        $roots = $this->roots();
        if ($roots->isFailure() || $roots->getValue() === []) {
            return false;
        }
        $schedules = $this->schedules->listAll()->log($this->resultHandler, __METHOD__);
        $task = $this->taskRegistry->keyFor(WriteNfoFiles::class);

        return $schedules->isSuccess() && !array_any($schedules->getValue(), static fn($schedule): bool => $schedule->taskKey === $task);
    }

    /**
     * Adds the preset and the schedule.
     *
     * @return Result<int> the schedule's id
     */
    public function add(): Result
    {
        if (!NfoWriteGate::isOpen($this->config)) {
            return Result::invalidArgumentFailure(NfoWriteGate::taskRefusal($this->taskRegistry->get($this->taskRegistry->keyFor(WriteNfoFiles::class))?->getLabel() ?? 'Write NFO Files'), LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $roots = $this->roots();
        if ($roots->isFailure()) {
            return $roots;
        }
        if ($roots->getValue() === []) {
            return Result::invalidArgumentFailure('No library holds a file Tabularr wrote yet.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $task = $this->taskRegistry->keyFor(WriteNfoFiles::class);
        $name = $this->presets->freeName(self::PRESET_NAME, $task)->log($this->resultHandler, __METHOD__);
        $preset = $name->isFailure() ? $name : $this->presets->createPreset(
            $name->getValue(),
            $task,
            'Writes again the NFO files Tabularr wrote, and no other.',
            [WriteNfoFiles::OPTION_OWN_ONLY => true, WriteNfoFiles::OPTION_REFRESH => true],
        )->log($this->resultHandler, __METHOD__);
        if ($preset->isFailure()) {
            return $preset;
        }
        $cadence = self::cadence();

        return $this->schedules->insertUserSchedule(
            self::SCHEDULE_NAME,
            $task,
            [$preset->getValue()],
            [],
            $roots->getValue(),
            $cadence,
            true,
            $cadence->nextDueUtcAfter($this->clock->now()),
        )->log($this->resultHandler, __METHOD__);
    }

    /** The cadence the schedule is added with. */
    public static function cadence(): ScheduleCadence
    {
        return new ScheduleCadence(1, ScheduleCadence::UNIT_MONTHS, self::TIME, self::MONTH_DAY);
    }

    /** @return Result<list<string>> the library paths that hold a file Tabularr wrote or filled tags into */
    private function roots(): Result
    {
        $paths = [];
        foreach ($this->libraries->getLibraries() as $library) {
            foreach ($library->paths as $path) {
                $paths[] = $path->path;
            }
        }

        return $this->nfoFiles->writtenRoots($paths, filledToo: true)->log($this->resultHandler, __METHOD__);
    }
}
