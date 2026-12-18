<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\MetadataProvider\Calibration\CalibrationLevel;
use App\MetadataProvider\Calibration\CalibrationRun;
use App\Tasks\System\MatcherCalibrationSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\SystemTaskLines;

/** Calibrate the Matcher names its run and its requests, and its bar counts the titles graded. */
final class MatcherCalibrationSystemTaskTest extends TestCase
{
    public function testTheLineNamesTheRunAndTheBarCountsTheTitles(): void
    {
        $run = new CalibrationRun(4, 'tmdb', CalibrationLevel::Folder, 'all', [], 9, CalibrationRun::FINISHED, 300, 280, 20, 0, '2026-12-17 10:00:00', null, null, []);
        $outcome = MatcherCalibrationSystemTask::outcome($run);

        self::assertSame('Calibration run 4 finished: 280 requests sent, 20 answered from the record. 300 titles graded.', $outcome->terminalMessage());
        SystemTaskLines::assertLeavesTheCountToTheBar($outcome);
    }
}
