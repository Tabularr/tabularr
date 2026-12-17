<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputDecisions;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\Staging\StagedReplacement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

#[CoversClass(StagedReplacement::class)]
final class StagedReplacementTest extends TestCase
{
    /**
     * The replaced row is rejected without Skip on Later Runs, and as a replacement, so the
     * staging run's row says a later run replaced it rather than that a person rejected it.
     */
    public function testRetireRejectsTheRowAsReplaced(): void
    {
        $decisions = $this->createMock(StagedOutputDecisions::class);
        $decisions->expects($this->once())->method('reject')
            ->with([7], false, false, true)
            ->willReturn(Result::successWithInt(1));

        $result = $this->replacement($decisions)->retire($this->row());

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** A row that could not be rejected stays, and the failure names its file and why. */
    public function testARowThatCouldNotBeRejectedFailsWithItsName(): void
    {
        $decisions = self::createStub(StagedOutputDecisions::class);
        $decisions->method('reject')->willReturn(Result::fileSystemFailure('The trash is not available.'));

        $result = $this->replacement($decisions)->retire($this->row());

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Show S01E01-E02.mkv', $result->getMessage());
        self::assertStringContainsString('The trash is not available.', $result->getMessage());
    }

    private function replacement(StagedOutputDecisions $decisions): StagedReplacement
    {
        return new StagedReplacement(self::createStub(Config::class), self::createStub(StagedOutputRepository::class), $decisions, new ResultHandler(new SpyLogger()));
    }

    private function row(): StagedOutput
    {
        return new StagedOutput(7, 3, 'split', 1, '/tv/Show S01E01-E02.mkv', 8, 1, [], 4, '2026-12-01 10:00:00');
    }
}
