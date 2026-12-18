<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Splitting\BlackScreenDetector;
use App\MediaProcessing\Splitting\FaintCutDetector;
use App\MediaProcessing\Splitting\SplitCutFinder;
use PHPUnit\Framework\TestCase;

/**
 * Builds the cut finder a split test runs, around the black-screen detector and chapter read it
 * gives, and a search for nearly black screens and scene changes that finds none unless the test
 * gives one.
 */
final class SplitCutFinderFactory extends TestCase
{
    public static function with(BlackScreenDetector $detector, ?FfprobeClient $chapters = null, ?FaintCutDetector $faint = null): SplitCutFinder
    {
        return new SplitCutFinder(
            $detector,
            $faint ?? self::faintFindingNothing(),
            $chapters ?? FfprobeChaptersFactory::none(),
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
        );
    }

    /** A search for nearly black screens and scene changes that runs and finds none. */
    public static function faintFindingNothing(): FaintCutDetector
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturn(Result::success());
        $runner->method('output')->willReturn('');

        return new FaintCutDetector($runner, self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class), ToolPaths::offPath());
    }
}
