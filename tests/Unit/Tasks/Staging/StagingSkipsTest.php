<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ResultHandler;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\Staging\StagingSkips;
use PHPUnit\Framework\TestCase;

/** Staging skips retain successful reads when the other read fails. */
final class StagingSkipsTest extends TestCase
{
    public function testStagedAndRejectedFilesKeepIndependentReasons(): void
    {
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->expects($this->once())->method('stagedFileIdsForTask')->with('split')->willReturn(Result::successWithArray([1 => true]));
        $repository->expects($this->once())->method('rejectionsForTask')->with('split')->willReturn(Result::successWithArray([1 => '2026-01-01', 2 => '2026-01-02 00:00:00', 3 => 'invalid']));
        $set = $this->skips($repository)->forTask('split');

        self::assertFalse($set->isEmpty());
        self::assertSame(FileReport::REASON_STAGED, $set->reportFor(1)?->summary);
        self::assertSame('Rejected on 2026-01-02, so this task skips it', $set->reportFor(2)?->summary);
        self::assertSame(FileReport::CODE_REJECTED, $set->reportFor(2)->code);
        self::assertSame('Rejected on -, so this task skips it', $set->reportFor(3)?->summary);
        self::assertNull($set->reportFor(4));
    }

    public function testFailedReadsLeaveOnlyThatHalfEmpty(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('stagedFileIdsForTask')->willReturnOnConsecutiveCalls(
            Result::databaseFailure('staged refused'),
            Result::successWithArray([1 => true]),
            Result::databaseFailure('staged refused'),
        );
        $repository->method('rejectionsForTask')->willReturnOnConsecutiveCalls(
            Result::successWithArray([2 => '2026-01-02 00:00:00']),
            Result::databaseFailure('rejection refused'),
            Result::databaseFailure('rejection refused'),
        );
        $skips = $this->skips($repository);
        $rejected = $skips->forTask('split');
        $staged = $skips->forTask('split');
        $empty = $skips->forTask('split');

        self::assertNull($rejected->reportFor(1));
        self::assertNotNull($rejected->reportFor(2));
        self::assertNotNull($staged->reportFor(1));
        self::assertNull($staged->reportFor(2));
        self::assertTrue($empty->isEmpty());
    }

    public function testARunThatReplacesAStagedOutputLetsOnlyThatTasksFileThrough(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('stagedFileIdsForTask')->willReturn(Result::successWithArray([1 => true, 2 => true, 3 => true]));
        $repository->method('rejectionsForTask')->willReturn(Result::successWithArray([]));
        $repository->method('findMany')->willReturnCallback(static fn(array $ids): Result => Result::successWithArray([
            new StagedOutput(7, 1, 'split', 1, '/a.mkv', 1, 1, [], 1, '2026-12-01 10:00:00'),
            new StagedOutput(8, 1, 'join', 2, '/b.mkv', 1, 1, [], 1, '2026-12-01 10:00:00'),
        ]));
        $set = $this->skips($repository)->forTask('split', [7, 8]);

        self::assertNull($set->reportFor(1), 'The replaced row of this task lets its file through.');
        self::assertNotNull($set->reportFor(2), 'A row of another task lets nothing through.');
        self::assertNotNull($set->reportFor(3));
    }

    public function testAFailedReadOfTheReplacedRowsLetsNothingThrough(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('stagedFileIdsForTask')->willReturn(Result::successWithArray([1 => true]));
        $repository->method('rejectionsForTask')->willReturn(Result::successWithArray([]));
        $repository->method('findMany')->willReturn(Result::databaseFailure('refused'));

        self::assertNotNull($this->skips($repository)->forTask('split', [7])->reportFor(1));
    }

    private function skips(StagedOutputRepository $repository): StagingSkips
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnMap([['general.date_format', 'iso'], ['general.timezone', 'UTC']]);

        return new StagingSkips($repository, new DateFormatterFactory($config, new AutomaticSettings()), new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
