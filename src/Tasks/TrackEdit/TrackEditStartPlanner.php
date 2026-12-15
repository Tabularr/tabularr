<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;

/**
 * Plans the files of a delayed Edit Tracks launch when its run starts, from what the launch kept
 * in {@see TrackEditPlanAtStart}, through the same {@see TrackEditLaunchPlanner} an undelayed
 * launch plans with at the call.
 *
 * A delayed trigger, such as Bazarr's, waits for the files to settle, so the run plans them once
 * the wait is over: a video that landed in a named folder during the wait is planned too, and a
 * file that changed during it is planned from its tracks now. What the launch would have said
 * about the plan, the files a preset skips and the tracks the presets remove, goes in the task log.
 */
class TrackEditStartPlanner
{
    public function __construct(
        private readonly TrackEditLaunchPlanner $launchPlanner,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The plan of a run whose launch left it to the start, or a no-op for a run whose launch
     * planned its files. A refusal only the plan finds is a failure with its reason.
     *
     * @param array<string, mixed> $options
     * @param list<string> $targetPaths
     * @param bool $readsDetailedFirst Whether the run reads a waiting file's Detailed MediaInfo
     *     itself, so the plan is made from it, as {@see TrackEditLaunchPlanner::compile()} says.
     * @return Result<array<string, mixed>|null>
     */
    public function plan(array $options, array $targetPaths, bool $runsAgain, bool $readsDetailedFirst = false): Result
    {
        $request = TrackEditPlanAtStart::fromOptions($options);
        if ($request === null) {
            return Result::noOp('The launch planned the files.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $this->logger->info('Planning the files now that the wait for them to settle is over.', LogCategory::forClass(self::class));
        $compiled = $this->launchPlanner->compile($request->presets, $request->mediaFileIds, $targetPaths, $runsAgain, $request->walksFolders, $readsDetailedFirst, $options)->log($this->resultHandler, __METHOD__);
        if ($compiled->isFailure()) {
            return $compiled;
        }
        $compilation = $compiled->getValue();
        $summary = $compilation->summary();
        if ($summary !== '') {
            $this->logger->info($summary, LogCategory::forClass(self::class));
        }

        return Result::successWithArray(
            $compilation->plan,
            'Planned ' . CountFormatter::withNoun(count($compilation->plan['entries']), 'file', 'files') . ' at the start of the run.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
