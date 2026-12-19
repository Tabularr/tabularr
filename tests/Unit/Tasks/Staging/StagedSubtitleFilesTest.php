<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\Staging\StagedSubtitleFiles;
use App\Tasks\User\Subtitles\ConvertEmbeddedPictureSubtitlesToSrtFiles;
use App\Tasks\User\Subtitles\CoverBurnedInSubtitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * Mirrors: src/Tasks/Staging/StagedSubtitleFiles.php
 *
 * A waiting subtitle file is an SRT file Convert Embedded Picture Subtitles to SRT Files holds
 * beside its video, and the reads and Save of Edit Subtitles trust a path outside every library
 * only for such a file.
 */
final class StagedSubtitleFilesTest extends TestCase
{
    private const string OCR = '/work/.tmp/Show.1a2b3c4d.srt';
    private const string COVER = '/work/.tmp/Show.5e6f7a8b.ass';

    public function testOnlyTheExactTempPathOfAnSrtFileWaitingFromTheOcrTaskIsWaiting(): void
    {
        $files = $this->files();

        self::assertSame([1, 41, '/tv/Show/Show.en.srt'], [$files->at(self::OCR)?->stagedId, $files->at(self::OCR)?->videoId, $files->at(self::OCR)?->finalPath]);
        self::assertNull($files->at('/work/.tmp/Other.1a2b3c4d.srt'), 'another file in the same folder');
        self::assertNull($files->at(self::OCR . '.bak'), 'a path that only begins the same');
        self::assertNull($files->at(self::COVER), 'a file another task added beside its video');
    }

    private function files(): StagedSubtitleFiles
    {
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('keyFor')->willReturnCallback(static fn(string $class): string => TaskKeys::of($class));
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('listWaiting')->willReturn(Result::successWithArray([
            new StagedOutput(1, 10, TaskKeys::of(ConvertEmbeddedPictureSubtitlesToSrtFiles::class), 41, '/tv/Show/Show.mkv', 3_000_000, 1, [
                new StagedFile(self::OCR, '/tv/Show/Show.en.srt', StagedFileRole::Beside, OutputKind::AddIndependent),
            ], 1000, '2026-12-01 10:00:00'),
            new StagedOutput(2, 11, TaskKeys::of(CoverBurnedInSubtitles::class), 41, '/tv/Show/Show.mkv', 3_000_000, 1, [
                new StagedFile(self::COVER, '/tv/Show/Show.en.ass', StagedFileRole::Beside, OutputKind::AddIndependent),
            ], 1000, '2026-12-01 10:00:00'),
        ], 'listed'));

        return new StagedSubtitleFiles($repository, $registry, new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
