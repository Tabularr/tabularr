<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\Staging\WaitingOutputCheck;
use App\Tasks\User\Audio\AddStereoAacTrack;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/** A change to an original outside a task run asks whether an output waits for that original. */
final class WaitingOutputCheckTest extends TestCase
{
    public function testAnOriginalWhoseOutputWaitsNamesTheTask(): void
    {
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->expects(self::once())->method('taskKeysWaitingAt')->with('/movies/Film (2001)/Film (2001).mkv')
            ->willReturn(Result::successWithArray([TaskKeys::of(AddStereoAacTrack::class)]));

        self::assertSame(
            NameMark::fromStars('The output of Add Stereo AAC Track is waiting in *Staged Files* for this file, so accept or reject it first. Nothing was restored.'),
            $this->check($repository)->refusalFor('/movies/Film (2001)/Film (2001).mkv'),
        );
    }

    public function testAnOriginalWithNothingWaitingHasNoRefusal(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('taskKeysWaitingAt')->willReturn(Result::successWithArray([]));

        self::assertNull($this->check($repository)->refusalFor('/movies/a.mkv'));
    }

    /** A read that fails lets the restore go ahead, as a failed read lets a task run's files through. */
    public function testAFailedReadHasNoRefusal(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('taskKeysWaitingAt')->willReturn(Result::databaseFailure('refused'));

        self::assertNull($this->check($repository)->refusalFor('/movies/a.mkv'));
    }

    private function check(StagedOutputRepository $repository): WaitingOutputCheck
    {
        return new WaitingOutputCheck($repository, new TaskRegistry(), new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
