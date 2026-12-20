<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Core\Utils\ResultHandler;
use App\Tasks\Plans\FileOperationNamePlanner;
use App\Tasks\Plans\MovePlan;
use App\Tasks\Plans\PlanDestinationsOfRun;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;

/**
 * The name check of a move compares each file only with the destinations of its own folder, so a
 * file of a plan of thousands of files takes no longer to check than a file of a small plan. The
 * plan's destinations are grouped by folder once, by {@see FileOperationNamePlanner::destinations()}.
 */
final class FileOperationNamePlannerScaleTest extends TestCase
{
    /** Files in each destination folder, as a season folder of episodes and their subtitles holds. */
    private const int PER_FOLDER = 40;

    public function testAFileOfALargePlanIsCheckedAsFastAsAFileOfASmallOne(): void
    {
        $planner = new FileOperationNamePlanner(FixedLongNameConfig::policy(), self::createStub(ResultHandler::class));
        $small = self::plan(400);
        $large = self::plan(20_000);

        // The same 400 files are checked in each plan, so only the plan's size differs. The
        // fastest of three rounds is kept, so a pause of the machine counts for neither side.
        $smallTime = self::fastestOfThree(fn(): float => self::checkFirst($planner, $small, 400));
        $largeTime = self::fastestOfThree(fn(): float => self::checkFirst($planner, $large, 400));

        self::assertLessThan(
            4.0,
            $largeTime / max($smallTime, 1e-6),
            sprintf('A plan of 20,000 files took %.1f ms to check 400 files, and a plan of 400 files %.1f ms, so each file is compared with the whole plan.', $largeTime * 1000, $smallTime * 1000),
        );
    }

    /**
     * Every run that checks names against its plan builds the plan's grouped destinations once,
     * through {@see PlanDestinationsOfRun}, because {@see FileOperationNamePlanner::destinations()}
     * reads every entry of the plan and a call for each file costs a large plan that much again.
     */
    public function testEveryRunBuildsThePlansDestinationsOnce(): void
    {
        $root = dirname(__DIR__, 4) . '/src';
        $callers = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (in_array($relative, ['Tasks/Plans/PlanDestinationsOfRun.php', 'Tasks/Plans/FileOperationNamePlanner.php'], true)) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (preg_match('/FileOperationNamePlanner::destinations\(/', $source) === 1) {
                $callers[] = $relative;
            }
        }
        sort($callers);

        self::assertSame([], $callers, 'These build the destinations of a plan themselves. Keep a PlanDestinationsOfRun on the task and pass $this->planDestinations->of($plan), so the plan is read once for the run.');
    }

    /** A move of `$files` files, half videos and half their subtitles, `PER_FOLDER` to a folder. */
    private static function plan(int $files): MovePlan
    {
        $entries = [];
        for ($i = 0; $i < $files; $i++) {
            $folder = sprintf('/media/Series/Show %d/Season 01', intdiv($i, self::PER_FOLDER));
            $episode = intdiv($i % self::PER_FOLDER, 2) + 1;
            $name = sprintf('Show - S01E%02d - Title', $episode) . ($i % 2 === 0 ? '.mkv' : '.en.srt');
            $entries[] = ['path' => '/old' . $folder . '/' . $name, 'new_path' => $folder . '/' . $name, 'media_file_id' => $i + 1];
        }
        $plan = MovePlan::fromArray(['version' => 1, 'destination_dir' => '/media/Series', 'entries' => $entries]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $move = $plan->getValue();
        self::assertInstanceOf(MovePlan::class, $move);

        return $move;
    }

    /** Seconds to check the first `$count` files of the plan, as a run checks them one by one. */
    private static function checkFirst(FileOperationNamePlanner $planner, MovePlan $plan, int $count): float
    {
        $destinations = FileOperationNamePlanner::destinations($plan);
        $started = hrtime(true);
        foreach (array_slice($plan->entries(), 0, $count) as $entry) {
            $fitted = $planner->fit((string) $entry->newPath, $destinations, $entry->path);
            self::assertTrue($fitted->isSuccess(), $fitted->getMessage());
        }

        return (hrtime(true) - $started) / 1e9;
    }

    /** @param \Closure(): float $measure */
    private static function fastestOfThree(\Closure $measure): float
    {
        return min($measure(), $measure(), $measure());
    }
}
