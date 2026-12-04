<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Cli\RunOptions;
use App\Config\SettingsRegistry;
use App\Core\Database\PlannerStatisticsRefresher;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\ScanPlannerStatistics;
use PHPUnit\Framework\TestCase;

/**
 * The scan's statistics checkpoint passes the registry's thresholds to the refresher, keeps a
 * dry run from writing statistics, and never turns a failed refresh into a failed scan.
 */
final class ScanPlannerStatisticsTest extends TestCase
{
    public function testItRefreshesWithTheRegistryThresholds(): void
    {
        $refresher = $this->createMock(PlannerStatisticsRefresher::class);
        $refresher->expects($this->once())
            ->method('refreshOutgrown')
            ->with(SettingsRegistry::SCAN_STATISTICS_MINIMUM_ROWS, SettingsRegistry::SCAN_STATISTICS_GROWTH_FACTOR)
            ->willReturn(Result::successWithArray(['media_files']));

        $this->checkpoint($refresher, dryRun: false)->refreshOutgrown();
    }

    public function testADryRunWritesNoStatistics(): void
    {
        $refresher = $this->createMock(PlannerStatisticsRefresher::class);
        $refresher->expects($this->never())->method('refreshOutgrown');

        $this->checkpoint($refresher, dryRun: true)->refreshOutgrown();
    }

    public function testAFailedRefreshIsLoggedAndNotThrown(): void
    {
        $refresher = self::createStub(PlannerStatisticsRefresher::class);
        $refresher->method('refreshOutgrown')->willReturn(Result::databaseFailure('database is locked'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('log')->with(LogLevel::Error, $this->stringContains('database is locked'));

        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn(false);
        (new ScanPlannerStatistics($refresher, $runOptions, new ResultHandler($logger)))->refreshOutgrown();
    }

    private function checkpoint(PlannerStatisticsRefresher $refresher, bool $dryRun): ScanPlannerStatistics
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn($dryRun);

        return new ScanPlannerStatistics($refresher, $runOptions, new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
