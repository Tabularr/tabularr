<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Core\Files\SilentShares;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\DetailedMediaInfoMode;
use App\Scheduling\Models\Schedule;
use App\Tasks\Execution\BackgroundTaskRoom;
use App\Tasks\Jobs\ActiveLibraryScans;

/**
 * Why the Read Detailed MediaInfo schedule is skipped this time, or an empty sentence when it runs.
 *
 * It skips while Detailed MediaInfo is set to Fast Scan Only, while no file holds a fast read,
 * and while a library scan runs or waits, because the scan has the drives to itself. It also
 * skips while every file that waits is on a share recorded as silent, which a run that gave the
 * share up records, so a NAS that is switched off costs one run of 2 minutes and one Events row
 * rather than one of each every 15 minutes. Each recorded share is asked through the guard, which
 * keeps a watch on a silent one and clears its record once it answers again. A skipped run reads
 * nothing and writes no run, so the schedule may ask every few minutes.
 */
final class DetailedMediaInfoScheduleSkips
{
    public function __construct(
        private readonly Config $config,
        private readonly MediaInfoRepository $mediainfoRepository,
        private readonly ActiveLibraryScans $scans,
        private readonly SilentShares $silentShares,
        private readonly UnreachableRootGuard $rootGuard,
        private readonly LibraryRegistry $libraryRegistry,
        private readonly BackgroundTaskRoom $room,
    ) {}

    /**
     * Whether files wait for the read and the server has no memory for it beside the runs at work.
     * The schedule asks again in a minute rather than at its next time, because the run starts as
     * soon as there is room, and asking keeps the note that the task waits.
     */
    public function waitsForMemory(Schedule $schedule): bool
    {
        return $schedule->isSystem() && $schedule->systemKey === ScheduleSeeder::READ_DETAILED_MEDIAINFO
            && !$this->room->mayStart($schedule->taskKey);
    }

    /** @return Result<string> */
    public function reasonFor(Schedule $schedule): Result
    {
        if (!$schedule->isSystem() || $schedule->systemKey !== ScheduleSeeder::READ_DETAILED_MEDIAINFO) {
            return self::runs();
        }
        $mode = DetailedMediaInfoMode::fromStored($this->config->settingString(DetailedMediaInfoMode::SETTING));
        if (!$mode->readsInBackground()) {
            return Result::successWithString(NameMark::fromStars('Skipped because *Detailed MediaInfo* is set to ') . $mode->label() . '.');
        }
        $waiting = $this->mediainfoRepository->hasFastReadFiles();
        if ($waiting->isFailure()) {
            return $waiting;
        }
        if ($waiting->getValue() !== true) {
            return Result::successWithString(NameMark::fromStars('Skipped because no file waits for its *Detailed MediaInfo*.'));
        }
        $scan = $this->scans->any();
        if ($scan->isFailure()) {
            return $scan;
        }

        if ($scan->getValue() === true) {
            return Result::successWithString('Skipped while a library scan is active.');
        }

        return $this->reasonForSilentShares();
    }

    /**
     * The sentence for a skip while every waiting file is on a share recorded as silent, or an
     * empty one. Asking the guard about a recorded share keeps a watch on it from this process, so
     * the record holds while the share stays away and clears once it answers.
     *
     * @return Result<string>
     */
    private function reasonForSilentShares(): Result
    {
        $silent = [];
        foreach (array_keys($this->silentShares->all()) as $root) {
            if (!$this->rootGuard->shouldProbe($root)) {
                $silent[] = $root;
            }
        }
        if ($silent === []) {
            return self::runs();
        }
        $elsewhere = $this->mediainfoRepository->hasFastReadFiles($this->onShares($silent));
        if ($elsewhere->isFailure()) {
            return $elsewhere;
        }

        return $elsewhere->getValue() === true ? self::runs() : Result::successWithString(sprintf(
            NameMark::fromStars('Skipped because every file that waits for its *Detailed MediaInfo* is on %s, which %s not answer.'),
            ListWords::joined($silent),
            count($silent) === 1 ? 'does' : 'do',
        ));
    }

    /**
     * The paths whose files are on the silent shares: each share's root, and each configured
     * library path on one of them as it is spelled in the configuration.
     *
     * The guard keys a Windows share by its host and share name in lower case, and the rows keep
     * the library path as it was configured, such as `//NAS/Media/Films`, while the file scope
     * compares spellings as they are. Without the library paths, the files of a share configured
     * with capitals counted as elsewhere, and the schedule ran every time and gave the share up.
     *
     * @param list<string> $silent
     * @return list<string>
     */
    private function onShares(array $silent): array
    {
        $paths = $silent;
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            foreach ($library->paths as $libraryPath) {
                if ($libraryPath->path !== '' && in_array($this->rootGuard->rootOf($libraryPath->path), $silent, true)) {
                    $paths[] = $libraryPath->path;
                }
            }
        }

        return array_values(array_unique($paths));
    }

    /** @return Result<string> */
    private static function runs(): Result
    {
        return Result::successWithString('', '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
