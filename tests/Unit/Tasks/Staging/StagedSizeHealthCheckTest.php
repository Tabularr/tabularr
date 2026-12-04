<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Config\Config;
use App\Core\Health\HealthSeverity;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\ResultHandler;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\Staging\StagedSizeHealthCheck;
use PHPUnit\Framework\TestCase;

/**
 * The size warning is off at 0, stays quiet at or under the threshold, and past it names the
 * size and where to act on it.
 */
final class StagedSizeHealthCheckTest extends TestCase
{
    public function testPastTheThresholdItNamesTheSizeAndThePage(): void
    {
        $issues = $this->check(200, 212 * 1024 ** 3)->issues();

        self::assertCount(1, $issues);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('Staged files use 212 GB. Accept or reject some in Staged Files.', $issues[0]->message);
        self::assertSame('/staged', $issues[0]->actionUrl);
    }

    public function testAtOrUnderTheThresholdItIsQuiet(): void
    {
        self::assertSame([], $this->check(200, 200 * 1024 ** 3)->issues());
    }

    public function testFailedSizeReadsDoNotProduceAnIssue(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('totalBytes')->willReturn(Result::databaseFailure('read refused'));

        self::assertSame([], $this->check(1, 0, $repository)->issues());
        self::assertSame([], $this->check(1, 0)->issues());
    }

    public function testZeroTurnsTheWarningOffWithoutReadingTheTable(): void
    {
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->expects($this->never())->method('totalBytes');

        self::assertSame([], $this->check(0, 0, $repository)->issues());
    }

    private function check(int $thresholdGb, int $bytes, ?StagedOutputRepository $repository = null): StagedSizeHealthCheck
    {
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn($thresholdGb);
        if ($repository === null) {
            $repository = self::createStub(StagedOutputRepository::class);
            $repository->method('totalBytes')->willReturn(Result::successWithInt($bytes));
        }

        return new StagedSizeHealthCheck($config, $repository, new ByteFormatter(), new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
