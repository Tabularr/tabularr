<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Facts;

use App\Connections\Servarr\Models\ServarrQualityProfile;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\MediaManager\MediaManagerFileReaders;
use App\Tasks\Facts\MediaManagerFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaManager\MediaManagerPorts;

/** MediaManagerFiles answers what the covering media manager's reader answers, in plain values. */
final class MediaManagerFilesTest extends TestCase
{
    private function files(ServarrProcessor $servarr, ?string $type = 'sonarr'): MediaManagerFiles
    {
        return new MediaManagerFiles(
            MediaManagerPorts::router(self::createStub(LoggerInterface::class), $type),
            new MediaManagerFileReaders(MediaManagerPorts::keyed(MediaManagerPorts::servarrRecords($servarr))),
            MediaManagerPorts::pathContexts($type),
        );
    }

    public function testTheManagerNameIsTheCoveringConnectionsName(): void
    {
        self::assertSame('Main', $this->files(self::createStub(ServarrProcessor::class))->managerName('/library/Show'));
        self::assertNull($this->files(self::createStub(ServarrProcessor::class), null)->managerName('/library/Show'));
    }

    public function testKnownFilePathsPassTheReadersAnswerThrough(): void
    {
        $servarr = self::createStub(ServarrProcessor::class);
        $servarr->method('getKnownFilePathsByTitlePath')->willReturn(Result::successWithArray(['Season 01/S01E01.mkv']));
        self::assertSame(['Season 01/S01E01.mkv'], $this->files($servarr)->knownFilePaths('/library/Show')->getValue());

        $servarr = self::createStub(ServarrProcessor::class);
        $servarr->method('getKnownFilePathsByTitlePath')->willReturn(Result::noOp('Sonarr has no series for this folder.'));
        self::assertTrue($this->files($servarr)->knownFilePaths('/library/Show')->isNoOp());
    }

    public function testAPathNoManagerCoversKnowsNoFiles(): void
    {
        $servarr = $this->createMock(ServarrProcessor::class);
        $servarr->expects(self::never())->method('getKnownFilePathsByTitlePath');
        $servarr->expects(self::never())->method('getEpisodeFilesCustomFormatScores');
        $servarr->expects(self::never())->method('getQualityProfile');
        $files = $this->files($servarr, null);

        $known = $files->knownFilePaths('/library/Show');
        self::assertTrue($known->isSuccess());
        self::assertSame([], $known->getValue());
        self::assertNull($files->fileFormatScores('/library/Show'));
        self::assertNull($files->qualityCutoff('/library/Show'));
    }

    public function testFormatScoresKeepTheReadersShape(): void
    {
        $scores = ['/library/Show/S01E01.mkv' => ['totalScore' => 25, 'breakdown' => [['id' => 3, 'name' => 'x265', 'score' => 25]]]];
        $servarr = self::createStub(ServarrProcessor::class);
        $servarr->method('getEpisodeFilesCustomFormatScores')->willReturn($scores);

        self::assertSame($scores, $this->files($servarr)->fileFormatScores('/library/Show'));
    }

    public function testTheQualityCutoffIsAnArrayOfTheProfilesTwoFacts(): void
    {
        $servarr = self::createStub(ServarrProcessor::class);
        $servarr->method('getQualityProfile')->willReturn(new ServarrQualityProfile('HD', true, 0, [], 0, 253, 10, [], [], 1));
        self::assertSame(['upgrade_allowed' => true, 'cutoff_format_score' => 253], $this->files($servarr)->qualityCutoff('/library/Show'));

        $servarr = self::createStub(ServarrProcessor::class);
        $servarr->method('getQualityProfile')->willReturn(null);
        self::assertNull($this->files($servarr)->qualityCutoff('/library/Show'));
    }
}
